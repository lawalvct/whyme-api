<?php

namespace App\Modules\Payments\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Payments\Enums\PaymentState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One attempt to collect money through a gateway (PAY01). Its ID is the reference the
 * gateway sees, so a webhook or verify answer always maps back to exactly one intent.
 */
#[Fillable(['payable_type', 'payable_id', 'payer_id', 'gateway', 'amount_kobo', 'currency'])]
class PaymentIntent extends Model
{
    use HasUlids;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'created',
        'currency' => 'NGN',
        'version' => 1,
        'check_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => PaymentState::class,
            'amount_kobo' => 'integer',
            'paid_amount_kobo' => 'integer',
            'fees_kobo' => 'integer',
            'check_attempts' => 'integer',
            'version' => 'integer',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'succeeded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    /**
     * @return HasMany<PaymentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     */
    public function scopeForPayable(Builder $query, string $type, string $id): void
    {
        $query->where('payable_type', $type)->where('payable_id', $id);
    }

    /**
     * Moves to a new state and records it (PRD §5): the caller holds the row lock.
     *
     * @param  array<string, mixed>  $data
     */
    public function transitionTo(PaymentState $to, string $source, array $data = []): void
    {
        $from = $this->state;
        $this->state = $to;
        $this->version++;
        $this->save();

        $this->events()->create([
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'source' => $source,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
