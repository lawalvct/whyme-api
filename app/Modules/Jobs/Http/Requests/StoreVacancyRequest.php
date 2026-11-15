<?php

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Taxonomy\Enums\CategoryType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreVacancyRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['nullable', 'string', 'max:64'],
            'category_id' => [
                'required', 'integer',
                Rule::exists('categories', 'id')->where('is_active', true)->where('type', CategoryType::Job->value),
            ],
            'location_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'title' => ['required', 'string', 'min:3', 'max:140'],
            'company_name' => ['nullable', 'string', 'min:2', 'max:120'],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
            'requirements' => ['nullable', 'string', 'max:3000'],
            'experience' => ['nullable', 'string', 'max:160'],
            'salary_min_kobo' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'salary_max_kobo' => ['nullable', 'integer', 'min:0', 'max:100000000000', 'gte:salary_min_kobo'],
            'deadline_at' => ['required', 'date', 'after:now'],
        ];
    }
}
