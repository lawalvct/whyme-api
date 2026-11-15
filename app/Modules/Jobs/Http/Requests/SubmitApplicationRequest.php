<?php

namespace App\Modules\Jobs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitApplicationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['nullable', 'string', 'max:64'],
            'cv_id' => ['nullable', 'string', 'ulid'],
            'cover_note' => ['nullable', 'string', 'max:2000'],
            'client_created_at' => ['nullable', 'date'],
        ];
    }
}
