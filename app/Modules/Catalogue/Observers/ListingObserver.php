<?php

namespace App\Modules\Catalogue\Observers;

use App\Modules\Catalogue\Jobs\SyncListingMedia;
use App\Modules\Catalogue\Models\Listing;

/**
 * Every status change, from any path (owner, moderator, expiry), re-syncs the
 * listing's public photos. Gallery edits dispatch the same job themselves.
 */
class ListingObserver
{
    public function saved(Listing $listing): void
    {
        if ($listing->wasChanged('status')) {
            SyncListingMedia::dispatch($listing->getKey())->afterCommit();
        }
    }

    public function deleted(Listing $listing): void
    {
        SyncListingMedia::dispatch($listing->getKey())->afterCommit();
    }

    public function restored(Listing $listing): void
    {
        SyncListingMedia::dispatch($listing->getKey())->afterCommit();
    }
}
