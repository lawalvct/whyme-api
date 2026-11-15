<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\ApplicationEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A job application as the applicant or the vacancy's employer sees it (JOB03, JOB04, AT13).
 *
 * Phone numbers and email addresses are never included (COM01). Both the time
 * the applicant prepared the application on their device (`client_created_at`)
 * and when the server recorded it (`submitted_at`) are returned separately (JOB04).
 *
 * @mixin Application
 */
class ApplicationResource extends JsonResource
{
    public const WITH = [
        'vacancy.location',
        'vacancy.category',
        'applicant',
        'employer',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $request->user();
        $role = $viewer !== null ? $this->roleOf($viewer) : 'applicant';
        $profile = is_array($this->profile_snapshot) ? $this->profile_snapshot : [];
        $cv = is_array($this->cv_snapshot) ? $this->cv_snapshot : [];

        return [
            'id' => $this->id,
            'number' => $this->number,
            'client_id' => $this->client_id,
            'role' => $role ?? 'applicant',
            'status' => $this->status->value,
            'status_note' => $this->status_note,
            'cover_note' => $this->cover_note,
            'vacancy' => $this->vacancy === null ? null : [
                'id' => $this->vacancy->id,
                'slug' => $this->vacancy->slug,
                'title' => $this->vacancy->title,
                'company_name' => $this->vacancy->company_name,
                'employment_type' => $this->vacancy->employment_type->value,
                'location' => [
                    'id' => $this->vacancy->location_id,
                    'name' => $this->vacancy->location?->name,
                ],
                'salary_min_kobo' => $this->vacancy->salary_min_kobo,
                'salary_max_kobo' => $this->vacancy->salary_max_kobo,
                'currency' => $this->vacancy->currency,
                'deadline_at' => $this->vacancy->deadline_at?->toIso8601String(),
                'is_open' => $this->vacancy->isOpenForApplications(),
            ],
            'applicant' => [
                'name' => (string) ($profile['name'] ?? $this->applicant?->publicName() ?? 'Applicant'),
                'headline' => isset($profile['headline']) ? (string) $profile['headline'] : null,
                'bio' => isset($profile['bio']) ? (string) $profile['bio'] : null,
                'location_name' => isset($profile['location_name']) ? (string) $profile['location_name'] : null,
                /** @var list<string> */
                'skills' => is_array($profile['skills'] ?? null) ? array_values($profile['skills']) : [],
                /** @var list<array{role: string, company: string, period?: string|null, summary?: string|null}> */
                'experience' => is_array($profile['experience'] ?? null) ? array_values($profile['experience']) : [],
                /** @var list<array{institution: string, qualification: string, year?: string|null}> */
                'education' => is_array($profile['education'] ?? null) ? array_values($profile['education']) : [],
            ],
            'cv' => [
                'id' => isset($cv['id']) ? (string) $cv['id'] : $this->cv_id,
                'title' => (string) ($cv['title'] ?? 'CV'),
                /** @var 'uploaded'|'generated' */
                'source' => (string) ($cv['source'] ?? 'uploaded'),
                'mime' => (string) ($cv['mime'] ?? 'application/pdf'),
                'size_bytes' => (int) ($cv['size_bytes'] ?? 0),
                'download_url' => $this->signedCvUrl(),
            ],
            'version' => $this->version,
            'client_created_at' => $this->client_created_at?->toIso8601String(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'shortlisted_at' => $this->shortlisted_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'withdrawn_at' => $this->withdrawn_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->map(fn (ApplicationEvent $e) => [
                    'to' => $e->to_state,
                    /** @var 'applicant'|'employer'|'admin'|'system' */
                    'actor' => $e->actor_type,
                    'note' => in_array($e->actor_type, ['applicant', 'employer'], true) ? $e->reason : null,
                    'at' => $e->created_at?->toIso8601String(),
                ])->values()->all()),
        ];
    }
}
