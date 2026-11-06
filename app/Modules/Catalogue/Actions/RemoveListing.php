<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The owner deletes a listing. It's soft-deleted, so offline caches receive a
 * tombstone and drop it instead of bringing it back (OFF06, LST07).
 */
class RemoveListing
{
    use LocksListings;

    public function handle(User $seller, Listing $listing): void
    {
        DB::transaction(function () use ($listing) {
            $fresh = $this->lockFresh($listing);
            $fresh->status = ListingStatus::Removed;
            $fresh->version++;
            $fresh->save();
            $fresh->delete();
        });

        Audit::record('listing.removed', $listing, actor: $seller);
    }
}
