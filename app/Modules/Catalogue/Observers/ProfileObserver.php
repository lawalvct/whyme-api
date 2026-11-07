<?php

namespace App\Modules\Catalogue\Observers;

use App\Modules\Catalogue\Models\Profile;
use App\Modules\Media\Jobs\SyncPublicMedia;

/**
 * A status change, from any path, re-syncs the profile's public images.
 * Gallery edits dispatch the same job themselves.
 */
class ProfileObserver
{
    public function saved(Profile $profile): void
    {
        if ($profile->wasChanged('status')) {
            SyncPublicMedia::after($profile);
        }
    }
}
