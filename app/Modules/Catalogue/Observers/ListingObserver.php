<?php

namespace App\Modules\Catalogue\Observers;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Media\Jobs\SyncPublicMedia;

/**
 * Every status change, from any path (owner, moderator, expiry), re-syncs the
 * listing's public photos. Gallery edits dispatch the same job themselves.
 */
class ListingObserver
{
    public function saved(Listing $listing): void
    {
        if ($listing->wasChanged('status')) {
            SyncPublicMedia::after($listing);
        }
    }

    public function deleted(Listing $listing): void
    {
        SyncPublicMedia::after($listing);
    }

    public function restored(Listing $listing): void
    {
        SyncPublicMedia::after($listing);
    }
}
