<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Services\ListingCaps;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Services\Gallery;
use App\Modules\Monetisation\Actions\ActivatePendingFeaturedPlacements;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a draft, or republishes a paused, rejected or expired listing (LST06).
 *
 * The seller row is locked while the plan cap is counted, so two devices can't
 * both take the last slot (AT04). Clear contact/payment details are refused;
 * risky text, photos no moderator has seen, or review being switched on, send
 * the listing to moderators. Photos still processing make it retry (OFF05).
 */
class SubmitListing
{
    use LocksListings;

    public function __construct(
        private readonly ListingCaps $caps,
        private readonly ContentScreening $content,
        private readonly Gallery $photos,
        private readonly Features $features,
    ) {}

    public function handle(User $seller, Listing $listing, int $version): Listing
    {
        $listing = DB::transaction(function () use ($seller, $listing, $version) {
            User::whereKey($seller->getKey())->lockForUpdate()->first();
            $fresh = $this->lockFresh($listing);
            $this->assertVersion($fresh, $version);

            if (! $fresh->status->canSubmit()) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            if (! $seller->fresh()->hasCapability($fresh->kind->requiredCapability())) {
                throw new ApiException('capability_required', 403, data: ['capability' => $fresh->kind->requiredCapability()->value]);
            }

            $this->assertComplete($fresh);
            $this->photos->assertSubmittable($fresh);

            $limit = $this->caps->limitFor($seller, $fresh->kind);
            $used = $this->caps->used($seller, $fresh->kind, $fresh->getKey());
            if ($used >= $limit) {
                throw new ApiException('listing_limit_reached', 422, data: ['limit' => $limit, 'used' => $used]);
            }

            $scan = $this->content->screen($fresh);
            $newPhotos = $this->photos->needsReview($fresh);
            $needsReview = ! $scan->isAllowed() || $newPhotos || $this->features->enabled('listings_require_review');

            $fresh->status = $needsReview ? ListingStatus::PendingReview : ListingStatus::Published;
            $fresh->moderation_flags = ReviewFlags::from($scan, $newPhotos);
            $fresh->status_reason = null;
            $fresh->submitted_at = now();
            $fresh->published_at = $needsReview ? $fresh->published_at : now();
            $fresh->version++;
            $fresh->save();

            if ($fresh->status === ListingStatus::Published) {
                app(ActivatePendingFeaturedPlacements::class)->handle($fresh);
                $fresh->refresh();
            }

            return $fresh;
        });

        Audit::record('listing.submitted', $listing, new: ['status' => $listing->status->value], actor: $seller);

        return $listing;
    }

    private function assertComplete(Listing $listing): void
    {
        $missing = [];

        if ($listing->kind === ListingKind::Product) {
            if ($listing->price_kobo === null) {
                $missing['price_kobo'] = [__('errors.listing_incomplete')];
            }
            if (empty($listing->fulfilment)) {
                $missing['fulfilment'] = [__('errors.listing_incomplete')];
            }
        }

        if ($missing !== []) {
            throw new ApiException('listing_incomplete', 422, fields: $missing);
        }
    }
}
