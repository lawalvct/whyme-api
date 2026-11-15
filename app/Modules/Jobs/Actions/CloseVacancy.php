<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Jobs\Actions\Concerns\LocksVacancies;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Closes a published or pending-review vacancy early so it stops accepting applications.
 * Closing a job never resets the employer's consumed free-first-job entitlement (JOB06).
 */
class CloseVacancy
{
    use LocksVacancies;

    public function handle(Vacancy $vacancy, int $version): Vacancy
    {
        $vacancy = DB::transaction(function () use ($vacancy, $version) {
            $fresh = $this->lockFresh($vacancy);
            $this->assertVersion($fresh, $version);

            if ($fresh->status === VacancyStatus::Closed) {
                return $fresh;
            }

            if (! $fresh->status->canClose()) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            $fresh->status = VacancyStatus::Closed;
            $fresh->closed_at = now();
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        Audit::record('vacancy.closed', $vacancy, new: ['status' => $vacancy->status->value], actor: $vacancy->employer);

        return $vacancy;
    }
}
