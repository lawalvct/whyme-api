<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Jobs\Actions\Concerns\LocksVacancies;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Services\Features;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Updates an employer's vacancy. A published vacancy whose text changes is
 * screened again and goes back to review when review is on or flags are raised (SAF04, SAF06).
 */
class UpdateVacancy
{
    use LocksVacancies;

    public const SCREENED_FIELDS = ['title', 'company_name', 'description', 'requirements', 'experience'];

    private const EDITABLE_FIELDS = [
        'category_id', 'location_id', 'title', 'company_name', 'employment_type',
        'description', 'requirements', 'experience', 'salary_min_kobo', 'salary_max_kobo', 'deadline_at',
    ];

    public function __construct(
        private readonly ContentScreening $content,
        private readonly Features $features,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Vacancy $vacancy, array $data): Vacancy
    {
        return DB::transaction(function () use ($vacancy, $data) {
            $fresh = $this->lockFresh($vacancy);

            if ($fresh->status === VacancyStatus::PendingReview) {
                throw $this->conflict($fresh, 'in_review');
            }

            $this->assertVersion($fresh, isset($data['version']) ? (int) $data['version'] : null);

            $fresh->fill(Arr::only($data, self::EDITABLE_FIELDS));
            if (! $fresh->isDirty()) {
                return $fresh;
            }

            $textChanged = $fresh->isDirty(self::SCREENED_FIELDS);
            $fresh->refreshSearchText();

            if ($fresh->status === VacancyStatus::Published && $textChanged) {
                $scan = $this->content->screen($fresh, self::SCREENED_FIELDS);
                if (! $scan->isAllowed() || $this->features->enabled('vacancies_require_review')) {
                    $fresh->status = VacancyStatus::PendingReview;
                    $fresh->moderation_flags = ReviewFlags::from($scan, false);
                    $fresh->submitted_at = now();
                }
            }

            $fresh->version++;
            $fresh->save();

            return $fresh;
        });
    }
}
