<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\JobEntitlement;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Settings;

/**
 * Enforces the first-free-job entitlement and paid standard/featured job credits (JOB05, JOB06, MON03, AT12).
 *
 * The first standard job is free for 30 days and is consumed only when a vacancy
 * is first published (never on draft creation or failed payment). The entitlement
 * record is kept permanently even if the vacancy is later closed or deleted.
 */
class JobEntitlementService
{
    public function __construct(private readonly Settings $settings) {}

    public function freeTermDays(): int
    {
        return (int) $this->settings->get('jobs.free_term_days', 30);
    }

    public function freeFirstEntitlement(User $employer): ?JobEntitlement
    {
        return JobEntitlement::where('employer_id', $employer->getKey())
            ->where('kind', JobEntitlement::KIND_FREE_FIRST)
            ->first();
    }

    /**
     * @return array{free_job_available: bool, free_job_consumed_at: string|null, free_term_days: int, standard_credits_available: int, featured_credits_available: int}
     */
    public function summaryFor(User $employer): array
    {
        $freeFirst = $this->freeFirstEntitlement($employer);
        $hasPendingOrLiveSlot = Vacancy::where('employer_id', $employer->getKey())
            ->whereIn('status', [VacancyStatus::PendingReview, VacancyStatus::Published])
            ->exists();

        $standardCredits = JobEntitlement::where('employer_id', $employer->getKey())
            ->where('kind', JobEntitlement::KIND_STANDARD)
            ->whereNull('consumed_at')
            ->count();

        $featuredCredits = JobEntitlement::where('employer_id', $employer->getKey())
            ->where('kind', JobEntitlement::KIND_FEATURED)
            ->whereNull('consumed_at')
            ->count();

        return [
            'free_job_available' => $freeFirst === null && ! $hasPendingOrLiveSlot,
            'free_job_consumed_at' => $freeFirst?->consumed_at?->toIso8601String(),
            'free_term_days' => $this->freeTermDays(),
            'standard_credits_available' => $standardCredits,
            'featured_credits_available' => $featuredCredits,
        ];
    }

    public function assertCanSubmit(User $employer, Vacancy $vacancy, bool $preferFeatured = false): void
    {
        $existing = JobEntitlement::where('vacancy_id', $vacancy->getKey())->first();
        if ($existing !== null) {
            if ($existing->expires_at !== null && $existing->expires_at->isPast()) {
                throw new ApiException('job_entitlement_required', 422);
            }

            return;
        }

        if ($preferFeatured || $vacancy->is_featured) {
            $featured = JobEntitlement::where('employer_id', $employer->getKey())
                ->where('kind', JobEntitlement::KIND_FEATURED)
                ->whereNull('consumed_at')
                ->first();
            if ($featured === null) {
                throw new ApiException('job_entitlement_required', 422);
            }

            return;
        }

        $unconsumedPaid = JobEntitlement::where('employer_id', $employer->getKey())
            ->whereNull('consumed_at')
            ->first();
        if ($unconsumedPaid !== null) {
            return;
        }

        if ($this->freeFirstEntitlement($employer) !== null) {
            throw new ApiException('job_entitlement_required', 422);
        }

        $otherWaiting = Vacancy::where('employer_id', $employer->getKey())
            ->whereKeyNot($vacancy->getKey())
            ->whereIn('status', [VacancyStatus::PendingReview, VacancyStatus::Published])
            ->exists();

        if ($otherWaiting) {
            throw new ApiException('job_entitlement_required', 422);
        }
    }

    /**
     * Consumes the entitlement when a vacancy is published (must be called inside a DB transaction).
     */
    public function consumeOnPublish(User $employer, Vacancy $vacancy, bool $preferFeatured = false): JobEntitlement
    {
        User::whereKey($employer->getKey())->lockForUpdate()->first();

        $existing = JobEntitlement::where('vacancy_id', $vacancy->getKey())->lockForUpdate()->first();
        if ($existing !== null) {
            if ($existing->expires_at !== null && $existing->expires_at->isPast()) {
                throw new ApiException('job_entitlement_required', 422);
            }

            return $existing;
        }

        $wantsFeatured = $preferFeatured || (bool) $vacancy->is_featured;
        $now = now();

        if ($wantsFeatured) {
            $featuredPaid = JobEntitlement::where('employer_id', $employer->getKey())
                ->where('kind', JobEntitlement::KIND_FEATURED)
                ->whereNull('consumed_at')
                ->lockForUpdate()
                ->first();

            if ($featuredPaid !== null) {
                $featuredPaid->vacancy_id = $vacancy->getKey();
                $featuredPaid->consumed_at = $now;
                $featuredPaid->expires_at = $now->copy()->addDays($featuredPaid->term_days);
                $featuredPaid->save();

                return $featuredPaid;
            }

            if ($preferFeatured) {
                throw new ApiException('job_entitlement_required', 422);
            }
        }

        // Prefer a standard credit first unless only a featured credit is left.
        $unconsumedPaid = JobEntitlement::where('employer_id', $employer->getKey())
            ->whereNull('consumed_at')
            ->orderByRaw("CASE WHEN kind = 'standard' THEN 0 ELSE 1 END")
            ->lockForUpdate()
            ->first();

        if ($unconsumedPaid !== null) {
            $unconsumedPaid->vacancy_id = $vacancy->getKey();
            $unconsumedPaid->consumed_at = $now;
            $unconsumedPaid->expires_at = $now->copy()->addDays($unconsumedPaid->term_days);
            $unconsumedPaid->save();

            return $unconsumedPaid;
        }

        if ($this->freeFirstEntitlement($employer) !== null) {
            throw new ApiException('job_entitlement_required', 422);
        }

        $termDays = $this->freeTermDays();

        return JobEntitlement::create([
            'employer_id' => $employer->getKey(),
            'kind' => JobEntitlement::KIND_FREE_FIRST,
            'vacancy_id' => $vacancy->getKey(),
            'term_days' => $termDays,
            'consumed_at' => $now,
            'expires_at' => $now->copy()->addDays($termDays),
        ]);
    }
}
