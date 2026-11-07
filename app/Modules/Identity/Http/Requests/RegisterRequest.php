<?php

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    use NormalisesPhone;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...NameRules::rules(required: true),
            ...$this->phoneRules(),
            'password' => ['required', 'string', 'min:8', 'max:128'],
            // The pass from POST /auth/otp/verify (sign-up in steps), or the code itself in one go.
            'registration_token' => ['required_without:code', 'nullable', 'string', 'size:64'],
            'code' => ['required_without:registration_token', 'nullable', 'digits:6'],
            ...$this->deviceRules(),
        ];
    }
}
