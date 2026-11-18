<?php

namespace App\Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'requests' => ['sometimes', 'boolean'],
            'jobs' => ['sometimes', 'boolean'],
            'listings' => ['sometimes', 'boolean'],
            'plans' => ['sometimes', 'boolean'],
            'sms' => ['sometimes', 'boolean'],
        ];
    }
}
