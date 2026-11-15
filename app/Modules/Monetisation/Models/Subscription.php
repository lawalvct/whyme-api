<?php

namespace App\Modules\Monetisation\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seller's Vendor Pro or Service Provider Pro subscription (MON01, MON04).
 */
#[Fillable([
    'user_id', 'plan', 'status', 'billing_purchase_id', 'term_days',
    'starts_at', 'ends_at', 'expired_processed_at',
])]
class Subscription extends Model
{
    use HasUlids;

    public const PLAN_VENDOR_PRO = 'vendor_pro';

    public const PLAN_PROVIDER_PRO = 'provider_pro';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'term_days' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'expired_processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<BillingPurchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(BillingPurchase::class, 'billing_purchase_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->ends_at !== null && $this->ends_at->isFuture();
    }

    /**
     * @param  Builder<Subscription>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE)->where('ends_at', '>', now());
    }
}
