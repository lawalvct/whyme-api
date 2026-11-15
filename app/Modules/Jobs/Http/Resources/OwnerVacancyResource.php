<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\Vacancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The employer's view of their own vacancy (JOB01, OFF06).
 *
 * @mixin Vacancy
 */
class OwnerVacancyResource extends JsonResource
{
    public const WITH = ['category', 'location'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'status' => $this->status->value,
            'status_reason' => $this->status_reason,
            'moderation_flags' => $this->moderation_flags ?? [],
            'category_id' => $this->category_id,
            'category' => [
                'id' => $this->category_id,
                'slug' => $this->category?->slug,
                'name' => $this->category?->label(),
            ],
            'location_id' => $this->location_id,
            'location' => [
                'id' => $this->location_id,
                'name' => $this->location?->name,
            ],
            'title' => $this->title,
            'slug' => $this->slug,
            'company_name' => $this->company_name,
            'employment_type' => $this->employment_type->value,
            'description' => $this->description,
            'requirements' => $this->requirements,
            'experience' => $this->experience,
            'salary_min_kobo' => $this->salary_min_kobo,
            'salary_max_kobo' => $this->salary_max_kobo,
            'currency' => $this->currency,
            'deadline_at' => $this->deadline_at?->toIso8601String(),
            'application_method' => $this->application_method,
            'is_open' => $this->isOpenForApplications(),
            'is_featured' => (bool) $this->is_featured,
            'featured_until' => $this->featured_until?->toIso8601String(),
            'applications_count' => (int) ($this->applications_count ?? 0),
            'version' => $this->version,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
