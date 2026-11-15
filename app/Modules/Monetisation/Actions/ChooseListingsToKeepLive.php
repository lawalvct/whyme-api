<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Services\ListingCaps;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Jobs\SyncPublicMedia;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Facades\DB;

/**
 * Lets a seller choose which listings stay live up to their current plan cap
 * when a Pro subscription expires (MON04, AT44, DEC13).
 *
 * Excess active listings are paused (never deleted), and chosen listings that
 * were paused due to plan limits are resumed back to Published.
 */
class ChooseListingsToKeepLive
{
    public function __construct(
        private readonly ListingCaps $caps,
        private readonly ContentScreening $content,
        private readonly Gallery $photos,
        private readonly Features $features,
    ) {}

    /**
     * @param  list<string>  $keepListingIds
     * @return array{kept_live_ids: list<string>, paused_ids: list<string>, cap: int}
     */
    public function handle(User $seller, ListingKind $kind, array $keepListingIds): array
    {
        $keepListingIds = array_values(array_unique($keepListingIds));
        $cap = $this->caps->limitFor($seller, $kind);

        if (count($keepListingIds) > $cap) {
            throw new ApiException('listing_limit_reached', 422, data: [
                'limit' => $cap,
                'requested' => count($keepListingIds),
            ]);
        }

        return DB::transaction(function () use ($seller, $kind, $keepListingIds, $cap) {
            User::whereKey($seller->getKey())->lockForUpdate()->first();

            $owned = Listing::where('seller_id', $seller->getKey())
                ->where('kind', $kind)
                ->whereIn('status', [ListingStatus::Published, ListingStatus::PendingReview, ListingStatus::Paused])
                ->lockForUpdate()
                ->get();

            $ownedById = $owned->keyBy('id');
            foreach ($keepListingIds as $id) {
                if (! $ownedById->has($id)) {
                    throw new ApiException('not_found', 404);
                }
            }

            $keptLiveIds = [];
            $pausedIds = [];

            // 1. Pause any currently slot-using listings that are NOT in $keepListingIds.
            foreach ($owned as $listing) {
                if ($listing->status->usesSlot() && ! in_array($listing->getKey(), $keepListingIds, true)) {
                    $listing->status = ListingStatus::Paused;
                    $listing->status_reason = 'plan_limit_paused';
                    $listing->version++;
                    $listing->save();
                    SyncPublicMedia::after($listing);
                    $pausedIds[] = $listing->getKey();
                }
            }

            // 2. Keep or resume the selected listings.
            foreach ($keepListingIds as $id) {
                /** @var Listing $listing */
                $listing = $ownedById->get($id);
                if ($listing->status === ListingStatus::Paused) {
                    $scan = $this->content->screen($listing);
                    $newPhotos = $this->photos->needsReview($listing);
                    $needsReview = ! $scan->isAllowed() || $newPhotos || $this->features->enabled('listings_require_review');

                    // A listing that was already published before being paused for plan limits and has no unapproved photos goes straight back to Published.
                    if ($listing->published_at !== null && $scan->isAllowed() && ! $newPhotos) {
                        $listing->status = ListingStatus::Published;
                    } else {
                        $listing->status = $needsReview ? ListingStatus::PendingReview : ListingStatus::Published;
                        $listing->published_at ??= $needsReview ? null : now();
                    }
                    $listing->status_reason = null;
                    $listing->version++;
                    $listing->save();
                    SyncPublicMedia::after($listing);
                }

                $keptLiveIds[] = $listing->getKey();
            }

            Audit::record('listings.keep_live_selected', $seller, new: [
                'kind' => $kind->value,
                'kept_live_ids' => $keptLiveIds,
                'paused_ids' => $pausedIds,
                'cap' => $cap,
            ], actor: $seller);

            return [
                'kept_live_ids' => $keptLiveIds,
                'paused_ids' => $pausedIds,
                'cap' => $cap,
            ];
        });
    }
}
