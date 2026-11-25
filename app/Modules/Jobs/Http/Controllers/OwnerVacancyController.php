<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Actions\CloseVacancy;
use App\Modules\Jobs\Actions\CreateVacancy;
use App\Modules\Jobs\Actions\RemoveVacancy;
use App\Modules\Jobs\Actions\SubmitVacancy;
use App\Modules\Jobs\Actions\UpdateVacancy;
use App\Modules\Jobs\Enums\ApplicationStatus;
use App\Modules\Jobs\Enums\VacancyStatus;
use App\Modules\Jobs\Http\Requests\StoreVacancyRequest;
use App\Modules\Jobs\Http\Requests\UpdateVacancyRequest;
use App\Modules\Jobs\Http\Requests\VacancyTransitionRequest;
use App\Modules\Jobs\Http\Resources\OwnerVacancyResource;
use App\Modules\Jobs\Models\Vacancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The employer's own vacancies. Another employer's vacancy returns 404.
 */
class OwnerVacancyController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(VacancyStatus::class)],
        ]);

        $vacancies = Vacancy::with(OwnerVacancyResource::WITH)
            ->withCount(['applications' => fn ($q) => $q->whereNotIn('status', ApplicationStatus::hiddenFromEmployer())])
            ->where('employer_id', $request->user()->getKey())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return OwnerVacancyResource::collection($vacancies);
    }

    public function store(StoreVacancyRequest $request, CreateVacancy $action): OwnerVacancyResource
    {
        $vacancy = $action->handle($request->user(), $request->validated());

        return OwnerVacancyResource::make($vacancy->load(OwnerVacancyResource::WITH));
    }

    public function show(Request $request, string $vacancy): OwnerVacancyResource
    {
        return OwnerVacancyResource::make($this->own($request, $vacancy));
    }

    public function update(UpdateVacancyRequest $request, string $vacancy, UpdateVacancy $action): OwnerVacancyResource
    {
        $updated = $action->handle($this->own($request, $vacancy), $request->validated());

        return OwnerVacancyResource::make($updated->load(OwnerVacancyResource::WITH));
    }

    public function submit(VacancyTransitionRequest $request, string $vacancy, SubmitVacancy $action): OwnerVacancyResource
    {
        $submitted = $action->handle(
            $request->user(),
            $this->own($request, $vacancy),
            (int) $request->validated('version'),
            (bool) $request->validated('prefer_featured', false),
        );

        return OwnerVacancyResource::make($submitted->load(OwnerVacancyResource::WITH));
    }

    public function close(VacancyTransitionRequest $request, string $vacancy, CloseVacancy $action): OwnerVacancyResource
    {
        $closed = $action->handle($this->own($request, $vacancy), (int) $request->validated('version'));

        return OwnerVacancyResource::make($closed->load(OwnerVacancyResource::WITH));
    }

    public function destroy(Request $request, string $vacancy, RemoveVacancy $action): Response
    {
        $action->handle($request->user(), $this->own($request, $vacancy));

        return response()->noContent();
    }

    private function own(Request $request, string $id): Vacancy
    {
        return Vacancy::with(OwnerVacancyResource::WITH)
            ->withCount(['applications' => fn ($q) => $q->whereNotIn('status', ApplicationStatus::hiddenFromEmployer())])
            ->where('employer_id', $request->user()->getKey())
            ->findOrFail($id);
    }
}
