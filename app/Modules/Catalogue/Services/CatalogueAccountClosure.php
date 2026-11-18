<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Catalogue\Models\SavedListing;
use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;

/**
 * Listings, shop and service profiles, and saved listings when an account is deleted. Listings
 * are removed and profiles hidden one by one, so the observers withdraw their public photos.
 * Orders keep their own snapshot of what was bought.
 */
class CatalogueAccountClosure implements AccountClosure
{
    public function blockers(User $user): array
    {
        return [];
    }

    public function close(User $user): void
    {
        Listing::where('seller_id', $user->getKey())->lockForUpdate()->get()->each(function (Listing $listing) {
            $listing->status = ListingStatus::Removed;
            $listing->version++;
            $listing->save();
            $listing->delete();
        });

        Profile::where('user_id', $user->getKey())->where('status', '!=', ProfileStatus::Hidden)->lockForUpdate()->get()
            ->each(function (Profile $profile) {
                $profile->status = ProfileStatus::Hidden;
                $profile->status_reason = 'account_deleted';
                $profile->version++;
                $profile->save();
            });

        SavedListing::where('user_id', $user->getKey())->delete();
    }
}
