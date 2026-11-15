<?php

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Enums\EmploymentType;
use App\Modules\Taxonomy\Enums\CategoryType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateVacancyRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'category_id' => [
                'sometimes', 'integer',
                Rule::exists('categories', 'id')->where('is_active', true)->where('type', CategoryType::Job->value),
            ],
            'location_id' => ['sometimes', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'title' => ['sometimes', 'string', 'min:3', 'max:140'],
            'company_name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'employment_type' => ['sometimes', Rule::enum(EmploymentType::class)],
            'description' => ['sometimes', 'string', 'min:20', 'max:5000'],
            'requirements' => ['nullable', 'string', 'max:3000'],
            'experience' => ['nullable', 'string', 'max:160'],
            'salary_min_kobo' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'salary_max_kobo' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'deadline_at' => ['sometimes', 'date', 'after:now'],
        ];
    }
}
