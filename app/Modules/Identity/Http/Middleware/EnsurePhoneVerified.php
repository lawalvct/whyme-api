<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PhoneNumber;
use App\Modules\Platform\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Critical actions need a phone number confirmed by SMS: the seller centre now,
 * and buying, service requests and chat when they are built. Accounts that
 * signed up with a code by email get 403 `phone_unverified` and confirm their
 * phone with POST /me/phone/code and POST /me/phone/verify.
 */
class EnsurePhoneVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->phone_verified_at === null) {
            throw new ApiException('phone_unverified', 403, data: ['phone' => PhoneNumber::mask($user->phone)]);
        }

        return $next($request);
    }
}
