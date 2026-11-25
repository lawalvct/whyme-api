<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Actions\ChangeApplicationState;
use App\Modules\Jobs\Actions\SubmitApplication;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Http\Requests\ApplicationActionRequest;
use App\Modules\Jobs\Http\Requests\SubmitApplicationRequest;
use App\Modules\Jobs\Http\Resources\ApplicationResource;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Media\Models\Upload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Job applications and employer applicant review (JOB03, JOB04, AT11, AT13).
 * Someone else's application is a 404, never a 403.
 */
class ApplicationController
{
    /**
     * My applications (`role=applicant`, default) or applications to my vacancies (`role=employer`).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'role' => ['nullable', Rule::in(['applicant', 'employer'])],
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
            'vacancy_id' => ['nullable', 'string', 'ulid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asEmployer = ($filters['role'] ?? 'applicant') === 'employer';

        $applications = Application::query()
            ->when(
                $asEmployer,
                fn ($q) => $q->where('employer_id', $user->getKey())
                    ->whereNotIn('status', ApplicationStatus::hiddenFromEmployer()),
                fn ($q) => $q->where('applicant_id', $user->getKey()),
            )
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['vacancy_id'] ?? null, fn ($q, $vacancyId) => $q->where('vacancy_id', $vacancyId))
            ->with(ApplicationResource::WITH)
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return ApplicationResource::collection($applications);
    }

    /**
     * Employer: list applications submitted to one of their own vacancies.
     */
    public function vacancyApplications(Request $request, string $vacancy): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
        ]);

        $ownedVacancy = Vacancy::where('employer_id', $request->user()->getKey())
            ->withTrashed()
            ->findOrFail($vacancy);

        $applications = Application::where('vacancy_id', $ownedVacancy->getKey())
            ->whereNotIn('status', ApplicationStatus::hiddenFromEmployer())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(ApplicationResource::WITH)
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return ApplicationResource::collection($applications);
    }

    /**
     * Counts of active applications waiting on the employer (`employer`) or active for the seeker (`applicant`).
     */
    public function counts(Request $request): JsonResponse
    {
        $id = $request->user()->getKey();

        return response()->json([
            'data' => [
                'employer' => Application::where('employer_id', $id)
                    ->whereIn('status', [ApplicationStatus::Applied, ApplicationStatus::Reviewing, ApplicationStatus::Shortlisted])
                    ->count(),
                'applicant' => Application::where('applicant_id', $id)
                    ->whereIn('status', [ApplicationStatus::Applied, ApplicationStatus::Reviewing, ApplicationStatus::Shortlisted])
                    ->count(),
            ],
        ]);
    }

    /**
     * Seeker: submit an application to a published vacancy (JOB03, JOB04, AT11).
     */
    public function store(SubmitApplicationRequest $request, string $vacancy, SubmitApplication $action): ApplicationResource
    {
        $application = $action->handle($request->user(), $vacancy, $request->validated());

        return ApplicationResource::make($this->load($application));
    }

    public function show(Request $request, string $application): ApplicationResource
    {
        return ApplicationResource::make($this->load($this->find($request->user(), $application)));
    }

    /**
     * Employer: mark an application as `reviewing`.
     */
    public function review(ApplicationActionRequest $request, string $application, ChangeApplicationState $action): ApplicationResource
    {
        return $this->act($request, $application, 'review', $action);
    }

    /**
     * Employer: shortlist an applicant (`shortlisted`).
     */
    public function shortlist(ApplicationActionRequest $request, string $application, ChangeApplicationState $action): ApplicationResource
    {
        return $this->act($request, $application, 'shortlist', $action);
    }

    /**
     * Employer: accept an applicant (`accepted`).
     */
    public function accept(ApplicationActionRequest $request, string $application, ChangeApplicationState $action): ApplicationResource
    {
        return $this->act($request, $application, 'accept', $action);
    }

    /**
     * Employer: reject an applicant (`rejected`), with an optional note.
     */
    public function reject(ApplicationActionRequest $request, string $application, ChangeApplicationState $action): ApplicationResource
    {
        return $this->act($request, $application, 'reject', $action);
    }

    /**
     * Applicant: withdraw an application (`withdrawn`). Final for that vacancy.
     */
    public function withdraw(ApplicationActionRequest $request, string $application, ChangeApplicationState $action): ApplicationResource
    {
        return $this->act($request, $application, 'withdraw', $action);
    }

    /**
     * Streams the CV document snapshotted on an application from `media_private`.
     * Reached only via a short-lived relative-signed link issued to the applicant
     * or the vacancy's employer (AT13, DEC18).
     */
    public function streamCv(string $application): StreamedResponse
    {
        $record = Application::findOrFail($application);
        $cv = is_array($record->cv_snapshot) ? $record->cv_snapshot : [];
        $storagePath = isset($cv['storage_path']) ? (string) $cv['storage_path'] : '';
        $mime = (string) ($cv['mime'] ?? 'application/pdf');
        $title = (string) ($cv['title'] ?? 'cv');

        $disk = Storage::disk(Upload::DISK);
        abort_unless($storagePath !== '' && $disk->exists($storagePath), 404);

        $ext = str_contains($mime, 'wordprocessingml') ? 'docx' : 'pdf';
        $safeSlug = Str::slug($title) ?: 'cv';
        $filename = "{$safeSlug}.{$ext}";

        return $disk->response($storagePath, $filename, [
            'Content-Type' => $mime,
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
            'Cache-Control' => 'private, max-age=1800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  'review'|'shortlist'|'accept'|'reject'|'withdraw'  $name
     */
    private function act(ApplicationActionRequest $request, string $application, string $name, ChangeApplicationState $action): ApplicationResource
    {
        $found = $this->find($request->user(), $application);
        $changed = $action->handle(
            $request->user(),
            $found,
            $name,
            (int) $request->validated('version'),
            $request->validated('note'),
        );

        return ApplicationResource::make($this->load($changed));
    }

    private function find(User $user, string $id): Application
    {
        return Application::for($user)->findOrFail($id);
    }

    private function load(Application $application): Application
    {
        return $application->load([...ApplicationResource::WITH, 'events']);
    }
}
