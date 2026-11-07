<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Sign-up in steps: once the code is confirmed (POST /auth/otp/verify) the
 * person gets a one-time pass for the last step (name and password), so the
 * code's 5 minutes don't run out while they type. The pass remembers what the
 * code confirmed: the phone by SMS, or the email it was sent to.
 *
 * Only a hash of the pass is kept, in the cache, for 30 minutes. After it has
 * created an account it remembers which one for the same 30 minutes, so a
 * last step whose answer was lost can be sent again (RegisterUser::replay).
 */
class RegistrationPasses
{
    private const TTL_MINUTES = 30;

    public function issue(string $phone, string $channel, ?string $email): string
    {
        $pass = Str::random(64);
        Cache::put($this->key($pass), ['phone' => $phone, 'channel' => $channel, 'email' => $email], now()->addMinutes(self::TTL_MINUTES));

        return $pass;
    }

    public function ttlSeconds(): int
    {
        return self::TTL_MINUTES * 60;
    }

    /**
     * Uses the pass up. Null when it's unknown, expired, already used, or for another phone.
     *
     * @return array{phone: string, channel: string, email: ?string}|null
     */
    public function claim(string $pass, string $phone): ?array
    {
        /** @var array{phone: string, channel: string, email: ?string}|null $entry */
        $entry = Cache::pull($this->key($pass));

        return $entry !== null && hash_equals($entry['phone'], $phone) ? $entry : null;
    }

    /** Remembers the account this pass created. */
    public function markUsed(string $pass, User $user): void
    {
        Cache::put($this->key($pass).':account', ['user_id' => $user->getKey(), 'phone' => $user->phone], now()->addMinutes(self::TTL_MINUTES));
    }

    /** The account this pass created for this phone, if it did so in the last 30 minutes. */
    public function createdAccount(string $pass, string $phone): ?User
    {
        /** @var array{user_id: string, phone: string}|null $used */
        $used = Cache::get($this->key($pass).':account');
        if ($used === null || ! hash_equals($used['phone'], $phone)) {
            return null;
        }

        return User::find($used['user_id']);
    }

    /**
     * Runs the last step for one pass at a time (a double tap waits for the first).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function exclusively(string $pass, Closure $callback): mixed
    {
        return Cache::lock($this->key($pass).':lock', 15)->block(10, $callback);
    }

    private function key(string $pass): string
    {
        return 'registration-pass:'.hash('sha256', $pass);
    }
}
