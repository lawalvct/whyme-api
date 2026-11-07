<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Mail\AccountNoticeMail;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * Sends a code, or a notice, without revealing whether the phone has an
 * account (ACC03): the API response is the same either way.
 */
class RequestOtp
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * @param  string|null  $email  sign-up by email instead of SMS (the phone is still required)
     */
    public function handle(string $phone, OtpPurpose $purpose, ?string $ip, string $locale, ?string $email = null): void
    {
        if ($email !== null) {
            $this->signUpByEmail($phone, $email, $ip, $locale);

            return;
        }

        $user = User::where('phone', $phone)->first();

        match ($purpose) {
            // An existing user who tries to sign up gets a "sign in instead" SMS, not a code.
            OtpPurpose::Register => $user
                ? $this->otp->notify($phone, 'sms.already_registered', $locale)
                : $this->otp->send($phone, $purpose, $ip, $locale),
            // No code to numbers without an account: nothing to recover, and it saves SMS cost.
            // Accounts confirmed only by email get these codes by email.
            OtpPurpose::ResetPassword, OtpPurpose::NewDevice => $user
                ? $this->otp->sendToAccount($user, $purpose, $ip, $locale)
                : null,
            // Signed-in only (POST /me/phone/code); the request rules keep it out of here.
            OtpPurpose::VerifyPhone => null,
        };
    }

    private function signUpByEmail(string $phone, string $email, ?string $ip, string $locale): void
    {
        if (! $this->otp->emailCodesEnabled()) {
            throw new ApiException('email_otp_disabled', 403);
        }

        // The phone or the email already has an account: tell the inbox instead of sending a code.
        if (User::where('phone', $phone)->exists()) {
            $this->otp->notifyByEmail($email, new AccountNoticeMail('already_registered'), $locale);

            return;
        }
        if (User::withTrashed()->where('email', $email)->exists()) {
            $this->otp->notifyByEmail($email, new AccountNoticeMail('email_in_use'), $locale);

            return;
        }

        $this->otp->send($phone, OtpPurpose::Register, $ip, $locale, $email);
    }
}
