<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\Vacancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public view of a published job vacancy (JOB01, COM01, SAF01).
 * No phone or email fields exist here: seekers apply in-app through WHY ME.
 *
 * @mixin Vacancy
 */
class PublicVacancyResource extends JsonResource
{
    public const WITH = ['category', 'location', 'employer.capabilities', 'employerProfile'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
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
            'is_featured' => $this->isFeatured(),
            'featured_until' => $this->isFeatured() ? $this->featured_until?->toIso8601String() : null,
            'category' => [
                'id' => $this->category_id,
                'slug' => $this->category?->slug,
                'name' => $this->category?->label(),
            ],
            'location' => [
                'id' => $this->location_id,
                'name' => $this->location?->name,
            ],
            'employer' => [
                'id' => $this->employer_id,
                'company_name' => $this->employerProfile?->company_name ?? $this->company_name,
                'about' => $this->employerProfile?->about,
                'verified' => $this->employerIsVerified(),
            ],
            'published_at' => $this->published_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];
    }
}
