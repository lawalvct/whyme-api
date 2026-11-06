<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use Illuminate\Support\Facades\DB;

/**
 * The owner takes a published listing down for now. A paused listing frees its
 * plan slot and stays editable; resuming goes through SubmitListing (MON04).
 */
class PauseListing
{
    use LocksListings;

    public function handle(Listing $listing, int $version): Listing
    {
        return DB::transaction(function () use ($listing, $version) {
            $fresh = $this->lockFresh($listing);
            $this->assertVersion($fresh, $version);

            if ($fresh->status !== ListingStatus::Published) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            $fresh->status = ListingStatus::Paused;
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });
    }
}
