<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Identity\Services\PhoneNumber;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;

/**
 * A signed-in user confirms their phone number by SMS. Accounts that signed up
 * with a code by email have to do this before critical actions: the seller
 * centre now, buying, requests and chat when they arrive (EnsurePhoneVerified).
 */
class VerifyPhone
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * @return array{sent_to: string}
     */
    public function sendCode(User $user, ?string $ip): array
    {
        $this->assertUnverified($user);
        // Always SMS: the point is to prove the phone, whatever the account's email status.
        $this->otp->send($user->phone, OtpPurpose::VerifyPhone, $ip, $user->locale);

        return ['sent_to' => PhoneNumber::mask($user->phone)];
    }

    public function confirm(User $user, string $code): User
    {
        $this->assertUnverified($user);
        $this->otp->verify($user->phone, OtpPurpose::VerifyPhone, $code);

        $user->forceFill(['phone_verified_at' => now()])->save();
        Audit::record('user.phone_verified', $user, actor: $user);

        return $user;
    }

    private function assertUnverified(User $user): void
    {
        if ($user->phone_verified_at !== null) {
            throw new ApiException('phone_already_verified', 409);
        }
    }
}
