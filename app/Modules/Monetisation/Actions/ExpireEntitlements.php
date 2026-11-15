<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingCaps;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Media\Jobs\SyncPublicMedia;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Expires past-due Pro subscriptions and Featured placements (MON04, MON05, AT44, DEC13).
 *
 * When a Pro subscription expires and the seller has no newer active subscription for that
 * plan, excess active listings above the Basic cap are paused (`status_reason = 'plan_limit_paused'`),
 * never deleted. The seller can then swap which listings stay live via `ChooseListingsToKeepLive`.
 */
class ExpireEntitlements
{
    public function __construct(private readonly ListingCaps $caps) {}

    /**
     * @return array{expired_subscriptions: int, paused_listings: int, expired_placements: int}
     */
    public function handle(): array
    {
        $now = now();
        $expiredSubscriptions = 0;
        $pausedListings = 0;
        $expiredPlacements = 0;

        $dueSubscriptions = Subscription::where('status', Subscription::STATUS_ACTIVE)
            ->where('ends_at', '<=', $now)
            ->get();

        foreach ($dueSubscriptions as $subscription) {
            DB::transaction(function () use ($subscription, $now, &$expiredSubscriptions, &$pausedListings) {
                $locked = Subscription::whereKey($subscription->getKey())->lockForUpdate()->first();
                if ($locked === null || $locked->status !== Subscription::STATUS_ACTIVE || $locked->ends_at->isFuture()) {
                    return;
                }

                $locked->status = Subscription::STATUS_EXPIRED;
                $locked->expired_processed_at = $now;
                $locked->save();
                $expiredSubscriptions++;

                // Check if the seller has another still-active subscription for this plan.
                $stillActive = Subscription::where('user_id', $locked->user_id)
                    ->where('plan', $locked->plan)
                    ->where('status', Subscription::STATUS_ACTIVE)
                    ->where('ends_at', '>', $now)
                    ->exists();

                if (! $stillActive) {
                    $kind = $locked->plan === Subscription::PLAN_VENDOR_PRO
                        ? ListingKind::Product
                        : ListingKind::Service;
                    $basicCap = $this->caps->basicLimit($kind);

                    $activeListings = Listing::where('seller_id', $locked->user_id)
                        ->where('kind', $kind)
                        ->whereIn('status', [ListingStatus::Published, ListingStatus::PendingReview])
                        ->orderByDesc('published_at')
                        ->orderByDesc('updated_at')
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($activeListings->slice($basicCap) as $excess) {
                        $excess->status = ListingStatus::Paused;
                        $excess->status_reason = 'plan_limit_paused';
                        $excess->version++;
                        $excess->save();
                        SyncPublicMedia::after($excess);
                        $pausedListings++;
                    }
                }

                Audit::record('subscription.expired', $locked, new: [
                    'plan' => $locked->plan,
                    'ended_at' => $locked->ends_at->toIso8601String(),
                ]);
            });
        }

        $duePlacements = FeaturedPlacement::where('status', FeaturedPlacement::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->get();

        foreach ($duePlacements as $placement) {
            DB::transaction(function () use ($placement, &$expiredPlacements) {
                $locked = FeaturedPlacement::whereKey($placement->getKey())->lockForUpdate()->first();
                if ($locked === null || $locked->status !== FeaturedPlacement::STATUS_ACTIVE || $locked->ends_at === null || $locked->ends_at->isFuture()) {
                    return;
                }

                $locked->status = FeaturedPlacement::STATUS_EXPIRED;
                $locked->save();
                $expiredPlacements++;
            });
        }

        Listing::whereNotNull('featured_until')
            ->where('featured_until', '<=', $now)
            ->update(['featured_until' => null]);

        Vacancy::where('is_featured', true)
            ->whereNotNull('featured_until')
            ->where('featured_until', '<=', $now)
            ->update(['is_featured' => false, 'featured_until' => null]);

        return [
            'expired_subscriptions' => $expiredSubscriptions,
            'paused_listings' => $pausedListings,
            'expired_placements' => $expiredPlacements,
        ];
    }
}
