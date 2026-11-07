<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Enums\OtpPurpose;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Confirms a sign-up code before the name and password step.
 */
class VerifyOtpRequest extends FormRequest
{
    use NormalisesPhone;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->phoneRules(),
            'purpose' => ['required', Rule::in([OtpPurpose::Register->value])],
            'code' => ['required', 'digits:6'],
        ];
    }
}
