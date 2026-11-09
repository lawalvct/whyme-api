<?php

namespace App\Modules\Payments\Models;

use App\Modules\Identity\Models\Admin;
use App\Modules\Payments\Enums\RefundState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money going back to the buyer through the gateway and transaction that collected it
 * (PAY08, DSP05). Its ID is the refund reference the gateway sees.
 */
class Refund extends Model
{
    use HasUlids;

    /** Every field is set by the refund actions. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'requested',
        'fee_kobo' => 0,
        'currency' => 'NGN',
        'check_attempts' => 0,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'state' => RefundState::class,
            'amount_kobo' => 'integer',
            'fee_kobo' => 'integer',
            'check_attempts' => 'integer',
            'version' => 'integer',
            'expected_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
        ];
    }

    /**
     * What the buyer actually receives: the amount taken off the order, less the share of
     * Paystack's checkout fee Paystack keeps (borne by the buyer, owner's decision DEC09).
     */
    public function toBuyerKobo(): int
    {
        return $this->amount_kobo - $this->fee_kobo;
    }

    /**
     * @return BelongsTo<PaymentIntent, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'approved_by');
    }

    /**
     * @return HasMany<RefundEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(RefundEvent::class)->orderBy('id');
    }

    /**
     * @param  Builder<Refund>  $query
     */
    public function scopeForPayable(Builder $query, string $type, string $id): void
    {
        $query->where('payable_type', $type)->where('payable_id', $id);
    }

    /**
     * Moves to a new state and records it. The caller holds the row lock.
     *
     * @param  array<string, mixed>  $data
     */
    public function transitionTo(RefundState $to, string $source, array $data = []): void
    {
        $from = $this->exists ? $this->getOriginal('state') : null;
        $this->state = $to;
        $this->version++;
        $this->save();

        $this->events()->create([
            'from_state' => $from instanceof RefundState ? $from->value : $from,
            'to_state' => $to->value,
            'source' => $source,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
