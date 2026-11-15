<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Actions\Concerns\LocksVacancies;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Soft-deletes an employer's vacancy. Any consumed `job_entitlements` record
 * remains in history so deleting and reposting cannot reset free eligibility (JOB06).
 */
class RemoveVacancy
{
    use LocksVacancies;

    public function handle(User $employer, Vacancy $vacancy): void
    {
        $removed = DB::transaction(function () use ($vacancy) {
            $fresh = $this->lockFresh($vacancy);
            $fresh->status = VacancyStatus::Closed;
            $fresh->closed_at ??= now();
            $fresh->version++;
            $fresh->save();
            $fresh->delete();

            return $fresh;
        });

        Audit::record('vacancy.removed', $removed, actor: $employer);
    }
}
