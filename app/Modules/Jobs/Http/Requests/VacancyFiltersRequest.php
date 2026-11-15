<?php

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VacancyFiltersRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'employment_type' => ['nullable', Rule::enum(EmploymentType::class)],
            'min_salary' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array{q: string|null, category_id: int|null, location_ids: list<int>|null, employment_type: string|null, min_salary: int|null}
     */
    public function filters(): array
    {
        $location = $this->validated('location_id');

        return [
            'q' => $this->validated('q'),
            'category_id' => $this->integerOrNull('category_id'),
            'location_ids' => $location === null ? null : app(TaxonomySnapshot::class)->locationWithDescendants((int) $location),
            'employment_type' => $this->validated('employment_type'),
            'min_salary' => $this->integerOrNull('min_salary'),
        ];
    }

    private function integerOrNull(string $key): ?int
    {
        $value = $this->validated($key);

        return $value === null ? null : (int) $value;
    }
}
