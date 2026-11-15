<?php

namespace App\Modules\Jobs\Actions\Concerns;

use App\Modules\Jobs\Http\Resources\OwnerVacancyResource;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * Every vacancy change re-reads the row under a lock and checks the version the
 * client edited, so a stale edit gets a conflict with the current record (OFF06, AT09).
 */
trait LocksVacancies
{
    private function lockFresh(Vacancy $vacancy): Vacancy
    {
        return Vacancy::whereKey($vacancy->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertVersion(Vacancy $fresh, ?int $version): void
    {
        if ($version !== null && $fresh->version !== $version) {
            throw $this->conflict($fresh, 'conflict');
        }
    }

    private function conflict(Vacancy $fresh, string $code): ApiException
    {
        return new ApiException($code, 409, data: [
            'data' => OwnerVacancyResource::make($fresh->load(['category', 'location']))->resolve(),
        ]);
    }
}
