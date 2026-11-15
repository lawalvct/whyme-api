<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Jobs\Actions\Concerns\LocksVacancies;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\JobEntitlement;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Jobs\Services\JobEntitlementService;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Moderator decisions on job vacancies (JOB01, JOB06, SAF06, SAF11).
 * Approving a vacancy consumes the employer's entitlement and starts the 30-day term.
 */
class ModerateVacancy
{
    use LocksVacancies;

    public function __construct(private readonly JobEntitlementService $entitlements) {}

    public function approve(Vacancy $vacancy, Admin $moderator): Vacancy
    {
        return $this->transition($vacancy, $moderator, [VacancyStatus::PendingReview], VacancyStatus::Published, null, 'vacancy.approved');
    }

    public function reject(Vacancy $vacancy, Admin $moderator, string $reason): Vacancy
    {
        return $this->transition($vacancy, $moderator, [VacancyStatus::PendingReview], VacancyStatus::Rejected, $reason, 'vacancy.rejected');
    }

    public function hide(Vacancy $vacancy, Admin $moderator, string $reason): Vacancy
    {
        return $this->transition($vacancy, $moderator, [VacancyStatus::Published, VacancyStatus::PendingReview], VacancyStatus::Hidden, $reason, 'vacancy.hidden');
    }

    public function restore(Vacancy $vacancy, Admin $moderator): Vacancy
    {
        return $this->transition($vacancy, $moderator, [VacancyStatus::Hidden], VacancyStatus::Published, null, 'vacancy.restored');
    }

    /**
     * @param  list<VacancyStatus>  $from
     */
    private function transition(Vacancy $vacancy, Admin $moderator, array $from, VacancyStatus $to, ?string $reason, string $action): Vacancy
    {
        $result = DB::transaction(function () use ($vacancy, $from, $to, $reason) {
            $fresh = $this->lockFresh($vacancy);

            if (! in_array($fresh->status, $from, true)) {
                throw new ApiException('invalid_transition', 409);
            }

            $old = $fresh->status;

            if ($to === VacancyStatus::Published) {
                $entitlement = $this->entitlements->consumeOnPublish($fresh->employer, $fresh, (bool) $fresh->is_featured);
                $fresh->published_at ??= now();
                $fresh->expires_at = $entitlement->expires_at;
                if ($entitlement->kind === JobEntitlement::KIND_FEATURED) {
                    $fresh->is_featured = true;
                    $fresh->featured_until = $entitlement->expires_at;
                }
            }

            $fresh->status = $to;
            $fresh->status_reason = $reason;
            $fresh->version++;
            $fresh->save();

            return [$fresh, $old];
        });

        [$fresh, $old] = $result;
        Audit::record($action, $fresh, ['status' => $old->value], ['status' => $to->value, 'reason' => $reason], $moderator);

        return $fresh;
    }
}
