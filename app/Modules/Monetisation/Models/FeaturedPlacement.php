<?php

namespace App\Modules\Monetisation\Models;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A 7-day or 30-day Featured placement on a product or service listing (MON02, MON05, AT45).
 *
 * The placement clock starts only when the listing is approved/published (`active`).
 * While the listing is in draft or moderation review, status stays `pending_approval`
 * with `starts_at` and `ends_at` null so the seller never loses paid time waiting for review.
 */
#[Fillable([
    'user_id', 'listing_id', 'billing_purchase_id', 'term_days',
    'status', 'starts_at', 'ends_at',
])]
class FeaturedPlacement extends Model
{
    use HasUlids;

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'term_days' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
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
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /**
     * @return BelongsTo<BillingPurchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(BillingPurchase::class, 'billing_purchase_id');
    }
}
