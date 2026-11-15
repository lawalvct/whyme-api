<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\CapabilityStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Submits a job application to a published vacancy (JOB03, JOB04, AT11, AT13).
 *
 * Applications prepared offline carry `client_id` and `client_created_at`: a replay
 * returns the same application (AT08), and both the offline creation time and the
 * server submission time are kept (JOB04). On submit, the server re-checks that the
 * vacancy is open, the deadline hasn't passed, and the employer is active (AT11).
 */
class SubmitApplication
{
    private const NUMBER_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly ContentGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated SubmitApplicationRequest input
     */
    public function handle(User $applicant, string $vacancyId, array $data): Application
    {
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null && ($existing = $this->existingByClient($applicant, (string) $clientId))) {
            return $existing;
        }

        $vacancy = Vacancy::with('employer')->withTrashed()->findOrFail($vacancyId);

        if ($vacancy->employer_id === $applicant->getKey()) {
            throw new ApiException('cannot_apply_own_job', 422);
        }

        if ($existingForVacancy = $this->existingForVacancy($applicant, $vacancy)) {
            if ($clientId !== null && $existingForVacancy->client_id === $clientId) {
                return $existingForVacancy;
            }

            throw new ApiException('already_applied', 422);
        }

        if (! $vacancy->isOpenForApplications() || $vacancy->employer === null || $vacancy->employer->isSuspended()) {
            throw new ApiException('job_closed', 422);
        }

        $cv = $this->resolveCv($applicant, $data['cv_id'] ?? null);

        $coverNote = isset($data['cover_note']) ? (trim((string) $data['cover_note']) ?: null) : null;
        $status = ApplicationStatus::Applied;
        $flags = null;

        if ($coverNote !== null) {
            $scan = $this->guard->scan($coverNote);
            if ($scan->isBlocked()) {
                throw new ApiException(
                    'content_blocked',
                    422,
                    fields: ['cover_note' => [__('errors.content_blocked')]],
                    data: ['reasons' => $scan->reasons],
                );
            }
            if ($scan->verdict === ScanVerdict::Hold) {
                $status = ApplicationStatus::Held;
                $flags = $scan->reasons;
            }
        }

        $now = now();
        $clientCreatedAt = ! empty($data['client_created_at'])
            ? Carbon::parse((string) $data['client_created_at'])
            : null;

        $seekerProfile = SeekerProfile::with('location')
            ->where('user_id', $applicant->getKey())
            ->first();

        $profileSnapshot = [
            'name' => $applicant->publicName(),
            'headline' => $seekerProfile?->headline,
            'bio' => $seekerProfile?->bio,
            'location_name' => $seekerProfile?->location?->name,
            'skills' => $seekerProfile?->skills ?? [],
            'experience' => $seekerProfile?->experience ?? [],
            'education' => $seekerProfile?->education ?? [],
        ];

        $cvSnapshot = [
            'id' => $cv->id,
            'title' => $cv->title,
            'source' => $cv->source->value,
            'mime' => $cv->mime,
            'size_bytes' => $cv->size_bytes,
            'storage_path' => $cv->storage_path,
        ];

        try {
            return DB::transaction(function () use (
                $applicant,
                $vacancy,
                $cv,
                $clientId,
                $coverNote,
                $status,
                $flags,
                $profileSnapshot,
                $cvSnapshot,
                $clientCreatedAt,
                $now,
            ) {
                $duplicate = Application::where('vacancy_id', $vacancy->getKey())
                    ->where('applicant_id', $applicant->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($duplicate !== null) {
                    if ($clientId !== null && $duplicate->client_id === $clientId) {
                        return $duplicate;
                    }

                    throw new ApiException('already_applied', 422);
                }

                UserCapability::firstOrCreate(
                    [
                        'user_id' => $applicant->getKey(),
                        'capability' => Capability::JobSeeker,
                    ],
                    [
                        'status' => CapabilityStatus::Active,
                        'activated_at' => $now,
                    ],
                );

                $application = new Application;
                $application->forceFill([
                    'number' => $this->number(),
                    'client_id' => $clientId,
                    'vacancy_id' => $vacancy->getKey(),
                    'employer_id' => $vacancy->employer_id,
                    'applicant_id' => $applicant->getKey(),
                    'cv_id' => $cv->getKey(),
                    'cover_note' => $coverNote,
                    'status' => $status,
                    'moderation_flags' => $flags,
                    'profile_snapshot' => $profileSnapshot,
                    'cv_snapshot' => $cvSnapshot,
                    'version' => 1,
                    'client_created_at' => $clientCreatedAt,
                    'submitted_at' => $now,
                ]);
                $application->save();

                $application->logEvent(null, $status->value, 'applicant', $applicant->getKey());

                return $application;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($clientId !== null && ($existing = $this->existingByClient($applicant, (string) $clientId))) {
                return $existing;
            }
            if ($this->existingForVacancy($applicant, $vacancy) !== null) {
                throw new ApiException('already_applied', 422);
            }

            throw $e;
        }
    }

    private function resolveCv(User $applicant, ?string $cvId): Cv
    {
        $query = Cv::where('user_id', $applicant->getKey());

        $cv = $cvId !== null
            ? $query->find($cvId)
            : $query->orderByDesc('is_default')->latest('created_at')->first();

        if ($cv === null) {
            throw new ApiException('cv_required', 422, fields: [
                'cv_id' => [__('errors.cv_required')],
            ]);
        }

        return $cv;
    }

    private function existingByClient(User $applicant, string $clientId): ?Application
    {
        return Application::where('applicant_id', $applicant->getKey())
            ->where('client_id', $clientId)
            ->first();
    }

    private function existingForVacancy(User $applicant, Vacancy $vacancy): ?Application
    {
        return Application::where('vacancy_id', $vacancy->getKey())
            ->where('applicant_id', $applicant->getKey())
            ->first();
    }

    /** AP- and eight characters people can read out over the phone (no 0/O, 1/I/L). */
    private function number(): string
    {
        do {
            $number = 'AP-';
            for ($i = 0; $i < 8; $i++) {
                $number .= self::NUMBER_ALPHABET[random_int(0, strlen(self::NUMBER_ALPHABET) - 1)];
            }
        } while (Application::where('number', $number)->exists());

        return $number;
    }
}
