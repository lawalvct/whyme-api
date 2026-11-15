<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Actions\Concerns\LocksVacancies;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\JobEntitlement;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Jobs\Services\JobEntitlementService;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Facades\DB;

/**
 * Submits a vacancy for publication (JOB01, JOB05, JOB06).
 *
 * Clear contact or off-platform payment details are refused; risky text or
 * `vacancies_require_review` sends the vacancy to moderators. When review is off,
 * the vacancy publishes immediately and consumes the entitlement.
 */
class SubmitVacancy
{
    use LocksVacancies;

    public function __construct(
        private readonly JobEntitlementService $entitlements,
        private readonly ContentScreening $content,
        private readonly Features $features,
    ) {}

    public function handle(User $employer, Vacancy $vacancy, int $version, bool $preferFeatured = false): Vacancy
    {
        $vacancy = DB::transaction(function () use ($employer, $vacancy, $version, $preferFeatured) {
            User::whereKey($employer->getKey())->lockForUpdate()->first();
            $fresh = $this->lockFresh($vacancy);
            $this->assertVersion($fresh, $version);

            if (! $fresh->status->canSubmit()) {
                throw $this->conflict($fresh, 'invalid_transition');
            }

            if (! $employer->fresh()->hasCapability(Capability::Employer)) {
                throw new ApiException('capability_required', 403, data: ['capability' => Capability::Employer->value]);
            }

            $this->assertComplete($fresh);
            $this->entitlements->assertCanSubmit($employer, $fresh, $preferFeatured);

            if ($preferFeatured) {
                $fresh->is_featured = true;
            }

            $scan = $this->content->screen($fresh, UpdateVacancy::SCREENED_FIELDS);
            $needsReview = ! $scan->isAllowed() || $this->features->enabled('vacancies_require_review');

            if (! $needsReview) {
                $entitlement = $this->entitlements->consumeOnPublish($employer, $fresh, $preferFeatured);
                $fresh->status = VacancyStatus::Published;
                $fresh->published_at = now();
                $fresh->expires_at = $entitlement->expires_at;
                if ($entitlement->kind === JobEntitlement::KIND_FEATURED) {
                    $fresh->is_featured = true;
                    $fresh->featured_until = $entitlement->expires_at;
                }
            } else {
                $fresh->status = VacancyStatus::PendingReview;
            }

            $fresh->moderation_flags = ReviewFlags::from($scan, false);
            $fresh->status_reason = null;
            $fresh->submitted_at = now();
            $fresh->closed_at = null;
            $fresh->version++;
            $fresh->save();

            return $fresh;
        });

        Audit::record('vacancy.submitted', $vacancy, new: ['status' => $vacancy->status->value], actor: $employer);

        return $vacancy;
    }

    private function assertComplete(Vacancy $vacancy): void
    {
        if ($vacancy->deadline_at === null || ! $vacancy->deadline_at->isFuture()) {
            throw new ApiException('deadline_past', 422, fields: [
                'deadline_at' => [__('errors.deadline_past')],
            ]);
        }

        if ($vacancy->salary_min_kobo !== null && $vacancy->salary_max_kobo !== null && $vacancy->salary_max_kobo < $vacancy->salary_min_kobo) {
            throw new ApiException('vacancy_incomplete', 422, fields: [
                'salary_max_kobo' => [__('errors.vacancy_incomplete')],
            ]);
        }
    }
}
