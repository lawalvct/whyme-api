<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Platform\Services\Audit;

/**
 * Starts the clock on any paid Featured placements waiting for moderation approval
 * when a listing becomes Published (MON05, AT45).
 */
class ActivatePendingFeaturedPlacements
{
    public function handle(Listing $listing): void
    {
        if ($listing->status !== ListingStatus::Published) {
            return;
        }

        $pending = FeaturedPlacement::where('listing_id', $listing->getKey())
            ->where('status', FeaturedPlacement::STATUS_PENDING_APPROVAL)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($pending->isEmpty()) {
            return;
        }

        $now = now();
        $cursor = ($listing->featured_until !== null && $listing->featured_until->isFuture())
            ? $listing->featured_until->copy()
            : $now->copy();

        foreach ($pending as $placement) {
            $startsAt = $cursor->copy();
            $endsAt = $startsAt->copy()->addDays($placement->term_days);

            $placement->status = FeaturedPlacement::STATUS_ACTIVE;
            $placement->starts_at = $startsAt;
            $placement->ends_at = $endsAt;
            $placement->save();

            $cursor = $endsAt;
            Audit::record('featured_placement.activated', $placement, new: [
                'listing_id' => $listing->getKey(),
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
            ]);
        }

        $listing->featured_until = $cursor;
        $listing->saveQuietly();
    }
}
