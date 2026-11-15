<?php

namespace App\Modules\Jobs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveSeekerProfileRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'location_id' => [
                'nullable',
                'integer',
                Rule::exists('locations', 'id')->where('is_active', true)->whereNot('type', 'state'),
            ],
            'headline' => ['nullable', 'string', 'max:160'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'skills' => ['nullable', 'array', 'max:20'],
            'skills.*' => ['required', 'string', 'max:80'],
            'experience' => ['nullable', 'array', 'max:10'],
            'experience.*.role' => ['required', 'string', 'max:120'],
            'experience.*.company' => ['required', 'string', 'max:120'],
            'experience.*.period' => ['required', 'string', 'max:80'],
            'experience.*.summary' => ['nullable', 'string', 'max:800'],
            'education' => ['nullable', 'array', 'max:10'],
            'education.*.qualification' => ['required', 'string', 'max:120'],
            'education.*.institution' => ['required', 'string', 'max:120'],
            'education.*.year' => ['required', 'string', 'max:40'],
            'discoverable' => ['sometimes', 'boolean'],
            'version' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
