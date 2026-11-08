<?php

namespace App\Modules\Messaging\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Created on the device when the person taps Send; a resend returns the same message.
            'client_id' => ['nullable', 'string', 'max:64'],
            'body' => ['required', 'string', 'max:2000'],
        ];
    }
}
