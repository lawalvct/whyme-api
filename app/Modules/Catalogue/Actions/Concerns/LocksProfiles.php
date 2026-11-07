<?php

namespace App\Modules\Catalogue\Actions\Concerns;

use App\Modules\Catalogue\Http\Resources\OwnerProfileResource;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * Profile changes re-read the row under a lock and check the version the client
 * edited, so a stale offline edit gets a conflict with the current record
 * instead of silently overwriting it (OFF06, AT09).
 */
trait LocksProfiles
{
    private function lockFresh(Profile $profile): Profile
    {
        return Profile::whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertVersion(Profile $fresh, ?int $version): void
    {
        if ($fresh->version !== $version) {
            throw $this->conflict($fresh, 'conflict');
        }
    }

    private function conflict(Profile $fresh, string $code): ApiException
    {
        return new ApiException($code, 409, data: [
            'data' => OwnerProfileResource::make($fresh->load(['category', 'location', 'media']))->resolve(),
        ]);
    }
}
