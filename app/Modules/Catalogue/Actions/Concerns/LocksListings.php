<?php

namespace App\Modules\Catalogue\Actions\Concerns;

use App\Modules\Catalogue\Http\Resources\OwnerListingResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * Every listing change re-reads the row under a lock and checks the version the
 * client edited, so a stale offline edit gets a conflict with the current record
 * instead of silently overwriting it (OFF06, AT09).
 */
trait LocksListings
{
    private function lockFresh(Listing $listing): Listing
    {
        return Listing::whereKey($listing->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertVersion(Listing $fresh, ?int $version): void
    {
        if ($version !== null && $fresh->version !== $version) {
            throw $this->conflict($fresh, 'conflict');
        }
    }

    private function conflict(Listing $fresh, string $code): ApiException
    {
        return new ApiException($code, 409, data: [
            'data' => OwnerListingResource::make($fresh->load(['category', 'location']))->resolve(),
        ]);
    }
}
