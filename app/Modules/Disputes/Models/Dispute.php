<?php

namespace App\Modules\Disputes\Models;

use App\Modules\Disputes\Enums\DisputeCategory;
use App\Modules\Disputes\Enums\DisputeOutcome;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A buyer's report of a problem with a paid order (DSP02). While it's active the
 * order's money stays held and the buyer can't confirm (DSP03). Staff resolve it.
 */
class Dispute extends Model
{
    use HasUlids;

    /** Every field is set by the Disputes actions. */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'open',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'category' => DisputeCategory::class,
            'state' => DisputeState::class,
            'outcome' => DisputeOutcome::class,
            'amount_kobo' => 'integer',
            'refund_kobo' => 'integer',
            'version' => 'integer',
            'evidence_due_at' => 'datetime',
            'resolved_at' => 'datetime',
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
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_to');
    }

    /**
     * @return HasMany<DisputeStatement, $this>
     */
    public function statements(): HasMany
    {
        return $this->hasMany(DisputeStatement::class)->orderBy('id');
    }

    /**
     * @return HasMany<DisputeEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(DisputeEvent::class)->orderBy('id');
    }

    /**
     * @param  Builder<Dispute>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNotNull('active_order_id');
    }

    /**
     * Sets a new state and logs it. The caller holds the row lock, bumps `version` and saves.
     *
     * @param  'buyer'|'seller'|'admin'|'system'  $actorType
     * @param  array<string, mixed>  $data
     */
    public function transition(DisputeState $to, string $actorType, string|int|null $actorId = null, ?string $reason = null, array $data = []): void
    {
        $from = $this->state;
        $this->state = $to;
        if (! $to->isActive()) {
            $this->active_order_id = null;
        }

        $this->events()->create([
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId === null ? null : (string) $actorId,
            'reason' => $reason,
            'data' => $data ?: null,
            'created_at' => now(),
        ]);
    }
}
