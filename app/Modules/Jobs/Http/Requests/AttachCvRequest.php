<?php

namespace App\Modules\Jobs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttachCvRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'upload_id' => ['required', 'string', 'max:64'],
            'title' => ['nullable', 'string', 'max:160'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
