<?php

namespace App\Modules\Jobs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateCvRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:160'],
            'locale' => ['nullable', 'string', Rule::in(['en', 'ig'])],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
