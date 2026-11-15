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
            // What it's about: a listing, a business/provider page, a service request, or a job application.
            'subject_type' => ['required', Rule::in(['listing', 'profile', 'service_request', 'job_application'])],
            'subject_id' => ['required', 'string', 'ulid'],
        ];
    }
}
