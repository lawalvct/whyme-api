<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\VerifyPhone;
use App\Modules\Identity\Http\Requests\ConfirmPhoneRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Confirming the signed-in user's phone number by SMS. A 403 `phone_unverified`
 * from any critical endpoint means: send a code here, then confirm it.
 */
class PhoneVerificationController
{
    /**
     * Text a 6-digit code to the account's phone. 409 `phone_already_verified` when there's nothing to do.
     */
    public function send(Request $request, VerifyPhone $action): JsonResponse
    {
        $sent = $action->sendCode($request->user(), $request->ip());

        return response()->json(['data' => [
            'sent_to' => $sent['sent_to'],
            'expires_in' => config('whyme.otp.ttl_seconds'),
            'resend_in' => config('whyme.otp.resend_cooldown_seconds'),
        ]], 202);
    }

    /**
     * Confirm the code. Returns the account with `phone_verified_at` set.
     */
    public function verify(ConfirmPhoneRequest $request, VerifyPhone $action): UserResource
    {
        $user = $action->confirm($request->user(), (string) $request->validated('code'));

        return UserResource::make($user->load('capabilities'));
    }
}
