<?php

namespace App\Modules\Messaging\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartConversationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // What it's about: a listing, or a business/provider page.
            'subject_type' => ['required', Rule::in(['listing', 'profile'])],
            'subject_id' => ['required', 'string', 'ulid'],
        ];
    }
}
