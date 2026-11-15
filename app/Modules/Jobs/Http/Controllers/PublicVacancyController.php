<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Discovery\Services\Synonyms;
use App\Modules\Discovery\Support\SearchQuery;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Http\Requests\VacancyFiltersRequest;
use App\Modules\Jobs\Http\Resources\PublicVacancyResource;
use App\Modules\Jobs\Models\Vacancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Guest browsing and search for job vacancies (JOB01, JOB06).
 * Active discovery returns only open, published vacancies whose deadline and
 * 30-day term have not passed.
 */
class PublicVacancyController
{
    public function index(
        VacancyFiltersRequest $request,
        Synonyms $synonyms,
    ): AnonymousResourceCollection {
        $filters = $request->filters();
        $query = Vacancy::openForDiscovery()
            ->with(PublicVacancyResource::WITH)
            ->matching($filters);

        $rawQuery = trim((string) ($filters['q'] ?? ''));
        if ($rawQuery !== '') {
            $parsed = SearchQuery::parse($rawQuery, $synonyms->map());
            if ($parsed->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($parsed->units as $alternatives) {
                    $query->where(function (Builder $unit) use ($alternatives) {
                        foreach ($alternatives as $term) {
                            $unit->orWhere('search_text', 'like', '%'.$term.'%');
                        }
                    });
                }
            }
        }

        $vacancies = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return PublicVacancyResource::collection($vacancies);
    }

    /**
     * One vacancy by its address: slug, older slug, or ID. Draft, pending-review,
     * rejected and moderator-hidden vacancies are never visible here (SAF06).
     */
    public function show(string $vacancy): PublicVacancyResource
    {
        $query = Vacancy::whereIn('status', [VacancyStatus::Published, VacancyStatus::Closed, VacancyStatus::Expired])
            ->with(PublicVacancyResource::WITH);

        return PublicVacancyResource::make(
            Vacancy::findForAddress($query, $vacancy),
        );
    }
}
