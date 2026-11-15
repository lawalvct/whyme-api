<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Mail\OtpCodeMail;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\Sms\SmsDeliveryFailed;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Features;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Six-digit codes: hashed at rest, short-lived, limited attempts, resend
 * cooldown (ACC03). Used only for signup, recovery, new devices and sensitive changes.
 *
 * Codes go by SMS. At sign-up a person may choose email instead (the phone
 * number is still required); the platform owner can switch that off any time
 * with the `signup_email_otp_enabled` flag. Accounts confirmed only by email
 * keep getting their codes by email while the flag is on.
 */
class OtpService
{
    public const EMAIL_FLAG = 'signup_email_otp_enabled';

    public function __construct(
        private readonly SmsGateway $sms,
        private readonly Features $features,
    ) {}

    public function emailCodesEnabled(): bool
    {
        return $this->features->enabled(self::EMAIL_FLAG);
    }

    /**
     * Sends a new code by SMS, or to `$email` when given.
     */
    public function send(string $phone, OtpPurpose $purpose, ?string $ip, ?string $locale = null, ?string $email = null): OtpChallenge
    {
        $this->assertCooldownPassed($phone, $purpose);

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $ttl = config('whyme.otp.ttl_seconds');
        $minutes = intdiv($ttl, 60);

        $challenge = OtpChallenge::create([
            'phone' => $phone,
            'purpose' => $purpose,
            'channel' => $email === null ? 'sms' : 'email',
            'email' => $email,
            'code_hash' => $this->hash($phone, $code),
            'expires_at' => now()->addSeconds($ttl),
            'ip' => $ip,
        ]);

        try {
            if ($email === null) {
                $this->sms->send($phone, __('sms.otp', ['code' => $code, 'minutes' => $minutes], $locale));
            } else {
                Mail::to($email)->locale($locale ?? app()->getLocale())->send(new OtpCodeMail($code, $minutes, $purpose));
            }
        } catch (SmsDeliveryFailed|TransportExceptionInterface $e) {
            if (self::bypassCode($purpose) !== null) {
                // The temporary bypass code is on: the user can still continue with it.
                report($e);

                return $challenge;
            }
            // Nothing went out: drop the code so the resend wait doesn't block another try.
            $challenge->delete();
            throw $this->unavailable($e, $email !== null);
        }

        return $challenge;
    }

    /**
     * A code for an existing account (new device, password reset): to its email
     * when the account was confirmed only by email and email codes are on,
     * otherwise by SMS.
     *
     * @return array{channel: 'sms'|'email', sent_to: string}
     */
    public function sendToAccount(User $user, OtpPurpose $purpose, ?string $ip, ?string $locale = null): array
    {
        $email = $this->usesEmail($user) ? (string) $user->email : null;
        $this->send($user->phone, $purpose, $ip, $locale ?? $user->locale, $email);

        return $email === null
            ? ['channel' => 'sms', 'sent_to' => PhoneNumber::mask($user->phone)]
            : ['channel' => 'email', 'sent_to' => self::maskEmail($email)];
    }

    public function usesEmail(User $user): bool
    {
        return $user->phone_verified_at === null
            && $user->email_verified_at !== null
            && $user->email !== null
            && $this->emailCodesEnabled();
    }

    /**
     * Sends a plain SMS notice instead of a code, e.g. "you already have an account".
     */
    public function notify(string $phone, string $translationKey, ?string $locale = null): void
    {
        try {
            $this->sms->send($phone, __($translationKey, [], $locale));
        } catch (SmsDeliveryFailed $e) {
            throw $this->unavailable($e, byEmail: false);
        }
    }

    /**
     * Sends an email notice instead of a code (the email sign-up couldn't go ahead).
     */
    public function notifyByEmail(string $email, Mailable $mail, ?string $locale = null): void
    {
        try {
            Mail::to($email)->locale($locale ?? app()->getLocale())->send($mail);
        } catch (TransportExceptionInterface $e) {
            throw $this->unavailable($e, byEmail: true);
        }
    }

    /**
     * The provider refused or couldn't be reached. The app shows "try again shortly";
     * the reason is reported for the team (sender ID, credit, mail server, outage).
     */
    private function unavailable(Throwable $e, bool $byEmail): ApiException
    {
        report($e);

        return new ApiException($byEmail ? 'email_unavailable' : 'sms_unavailable', 503, retryable: true);
    }

    /**
     * The temporary fixed code (config whyme.otp.bypass_code) when it is set and
     * allowed for this purpose; never for password reset, never for payout bank details
     * while payments use live keys, and never in production, even if OTP_BYPASS_CODE is
     * left in the live .env (Gate 7).
     */
    public static function bypassCode(?OtpPurpose $purpose = null): ?string
    {
        if (app()->environment('production')) {
            return null;
        }
        $code = trim((string) config('whyme.otp.bypass_code'));
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        // Never for password reset: anyone knowing the phone number could take over the account.
        if ($purpose === OtpPurpose::ResetPassword) {
            return null;
        }
        // Bank details redirect a seller's money, so only while payments are in test mode,
        // where no real money moves (testers can't receive SMS until the sender ID is approved).
        if ($purpose === OtpPurpose::PayoutAccount && ! self::paymentsInTestMode()) {
            return null;
        }

        return $code;
    }

    /** Paystack (the only gateway so far) is on test keys: transfers can't move real money. */
    private static function paymentsInTestMode(): bool
    {
        return str_starts_with((string) config('whyme.payments.paystack.secret_key'), 'sk_test_');
    }

    /** a****@gmail.com: enough to recognise the address on screen. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).str_repeat('*', max(1, mb_strlen($local) - 1)).'@'.$domain;
    }

    /**
     * Consumes the latest valid code and returns it (its channel says whether the
     * phone or the email was confirmed), or throws otp_invalid / otp_expired.
     * Failed attempts are committed even though the request fails.
     */
    public function verify(string $phone, OtpPurpose $purpose, string $code): OtpChallenge
    {
        $result = DB::transaction(function () use ($phone, $purpose, $code) {
            $challenge = OtpChallenge::where('phone', $phone)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->latest()
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->attempts >= config('whyme.otp.max_attempts')) {
                return 'otp_expired';
            }

            $challenge->increment('attempts');

            // The bypass code still needs a code to have been requested, so the
            // per-phone and per-IP send limits keep applying.
            $bypass = self::bypassCode($purpose);
            $usedBypass = $bypass !== null && hash_equals($bypass, $code);

            if (! $usedBypass && ! hash_equals($challenge->code_hash, $this->hash($phone, $code))) {
                return 'otp_invalid';
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            if ($usedBypass) {
                Log::warning('OTP bypass code used', ['phone' => PhoneNumber::mask($phone), 'purpose' => $purpose->value]);
            }

            return $challenge;
        });

        if (! $result instanceof OtpChallenge) {
            throw ApiException::field($result, 'code');
        }

        return $result;
    }

    private function assertCooldownPassed(string $phone, OtpPurpose $purpose): void
    {
        $cooldown = config('whyme.otp.resend_cooldown_seconds');
        $last = OtpChallenge::where('phone', $phone)->where('purpose', $purpose)->latest()->first();

        if ($last && $last->created_at->gt(now()->subSeconds($cooldown))) {
            $wait = (int) ceil($cooldown - $last->created_at->diffInSeconds(now()));

            throw new ApiException('too_many_requests', 429, retryable: true, headers: ['Retry-After' => (string) max(1, $wait)]);
        }
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }
}
