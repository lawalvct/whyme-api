<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Media\Services\Gallery;
use App\Modules\Monetisation\Actions\ActivatePendingFeaturedPlacements;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Moderator decisions on listings, each with a reason where the seller needs one
 * and an audit entry (LST06, TRU03, SAF11). A version bump makes any stale
 * offline edit by the seller conflict instead of overwriting the decision.
 */
class ModerateListing
{
    use LocksListings;

    public function __construct(private readonly Gallery $photos) {}

    public function approve(Listing $listing, Admin $moderator): Listing
    {
        return $this->transition($listing, $moderator, [ListingStatus::PendingReview], ListingStatus::Published, null, 'listing.approved');
    }

    public function reject(Listing $listing, Admin $moderator, string $reason): Listing
    {
        return $this->transition($listing, $moderator, [ListingStatus::PendingReview], ListingStatus::Rejected, $reason, 'listing.rejected');
    }

    public function hide(Listing $listing, Admin $moderator, string $reason): Listing
    {
        return $this->transition($listing, $moderator, [ListingStatus::Published, ListingStatus::PendingReview], ListingStatus::Hidden, $reason, 'listing.hidden');
    }

    /** Undo a mistaken hide, with the correction recorded (SAF11). */
    public function restore(Listing $listing, Admin $moderator): Listing
    {
        return $this->transition($listing, $moderator, [ListingStatus::Hidden], ListingStatus::Published, null, 'listing.restored');
    }

    /**
     * @param  list<ListingStatus>  $from
     */
    private function transition(Listing $listing, Admin $moderator, array $from, ListingStatus $to, ?string $reason, string $action): Listing
    {
        $result = DB::transaction(function () use ($listing, $from, $to, $reason) {
            $fresh = $this->lockFresh($listing);

            if (! in_array($fresh->status, $from, true)) {
                throw new ApiException('invalid_transition', 409);
            }

            // Publishing means the moderator has seen the photos shown with it, so
            // they may now be copied to the public disk. A photo still processing
            // hasn't been seen yet: try again once it's ready.
            if ($to === ListingStatus::Published) {
                if ($this->photos->hasProcessing($fresh)) {
                    throw new ApiException('photos_processing', 425, retryable: true);
                }
                $this->photos->approve($fresh);
            }

            $old = $fresh->status;
            $fresh->status = $to;
            $fresh->status_reason = $reason;
            if ($to === ListingStatus::Published) {
                $fresh->published_at = now();
            }
            $fresh->version++;
            $fresh->save();

            if ($to === ListingStatus::Published) {
                app(ActivatePendingFeaturedPlacements::class)->handle($fresh);
                $fresh->refresh();
            }

            return [$fresh, $old];
        });

        [$fresh, $old] = $result;
        Audit::record($action, $fresh, ['status' => $old->value], ['status' => $to->value, 'reason' => $reason], $moderator);

        return $fresh;
    }
}
