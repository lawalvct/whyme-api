<?php

namespace App\Modules\Payouts\Models;

use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Enums\PayoutState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The seller's share of one order, approved by WHY ME staff and sent by transfer
 * (docs/01 §8.3). Its ID is the transfer reference.
 */
class Payout extends Model
{
    use HasUlids;

    /** Every field is set by the Payouts actions. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'NGN',
        'commission_kobo' => 0,
        'check_attempts' => 0,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'state' => PayoutState::class,
            'account_snapshot' => 'array',
            'amount_kobo' => 'integer',
            'commission_kobo' => 'integer',
            'fees_kobo' => 'integer',
            'check_attempts' => 'integer',
            'version' => 'integer',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'second_approved_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /**
     * @return BelongsTo<PayoutAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PayoutAccount::class, 'payout_account_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'approved_by');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function secondApprover(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'second_approved_by');
    }

    /**
     * @return HasMany<PayoutEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PayoutEvent::class)->orderBy('id');
    }

    /**
     * @param  Builder<Payout>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereNotNull('active_order_id');
    }

    /**
     * Moves to a new state and records it. The caller holds the row lock.
     *
     * @param  'staff'|'seller'|'system'|'worker'|'webhook'|'reconcile'  $source
     * @param  array<string, mixed>  $data
     */
    public function transitionTo(PayoutState $to, string $source, string|int|null $actorId = null, array $data = []): void
    {
        $from = $this->exists ? $this->getOriginal('state') : null;
        $this->state = $to;
        if ($to === PayoutState::Cancelled) {
            $this->active_order_id = null;
        }
        $this->version++;
        $this->save();

        $this->events()->create([
            'from_state' => $from instanceof PayoutState ? $from->value : $from,
            'to_state' => $to->value,
            'source' => $source,
            'actor_id' => $actorId === null ? null : (string) $actorId,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
