<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Enums\OtpPurpose;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `channel: email` (with `email`) sends a sign-up code by email instead of SMS.
 * The phone number is still required. Recovery and new-device codes choose
 * their channel from the account, so `email` is only for sign-up.
 */
class RequestOtpRequest extends FormRequest
{
    use NormalisesPhone {
        prepareForValidation as normalisePhone;
    }

    protected function prepareForValidation(): void
    {
        $this->normalisePhone();
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $byEmail = $this->input('channel') === 'email';

        return [
            ...$this->phoneRules(),
            'purpose' => ['required', Rule::enum(OtpPurpose::class)->except(OtpPurpose::VerifyPhone), ...($byEmail ? [Rule::in([OtpPurpose::Register->value])] : [])],
            'channel' => ['nullable', Rule::in(['sms', 'email'])],
            'email' => [$byEmail ? 'required' : 'prohibited', 'string', 'email:rfc', 'max:191'],
        ];
    }

    /** The email to send the code to, or null for SMS. */
    public function email(): ?string
    {
        return $this->validated('channel') === 'email' ? (string) $this->validated('email') : null;
    }
}
