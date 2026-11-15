<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A seller adds or changes the bank account their payouts go to (FIN04, docs/01 §8.6).
 * Needs a fresh code (the temporary bypass only while Paystack is on test keys), the bank's own account name through the
 * gateway's lookup, and a change starts a cooling-off period before the next payout (DEC15).
 * The account holder is told by SMS either way.
 */
class SavePayoutAccount
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly OtpService $otp,
        private readonly Settings $settings,
    ) {}

    /**
     * The bank's name for an account, to show the seller before they confirm. Not saved.
     */
    public function lookup(User $seller, string $bankCode, string $accountNumber): string
    {
        $this->ensureSeller($seller);
        $resolved = $this->resolve($bankCode, $accountNumber);
        // Saving within the next half hour uses this answer instead of asking the bank again.
        Cache::put($this->lookupKey($seller, $bankCode, $accountNumber), $resolved, now()->addMinutes(30));

        return $resolved['account_name'];
    }

    public function handle(User $seller, string $bankCode, string $accountNumber, string $code): PayoutAccount
    {
        $this->ensureSeller($seller);
        // The bank first, the code last: a bank hiccup mustn't use up the seller's code.
        $resolved = Cache::get($this->lookupKey($seller, $bankCode, $accountNumber)) ?? $this->resolve($bankCode, $accountNumber);
        $this->otp->verify($seller->phone, OtpPurpose::PayoutAccount, $code);
        Cache::forget($this->lookupKey($seller, $bankCode, $accountNumber));

        $account = DB::transaction(function () use ($seller, $bankCode, $accountNumber, $resolved) {
            $account = PayoutAccount::where('user_id', $seller->getKey())->lockForUpdate()->first();
            $changing = $account !== null;
            $old = $account?->only(['bank_name', 'account_last4', 'account_name']);
            $account ??= new PayoutAccount;

            $account->forceFill([
                'user_id' => $seller->getKey(),
                'bank_code' => $bankCode,
                'bank_name' => $resolved['bank_name'],
                'account_number' => $accountNumber,
                'account_last4' => substr($accountNumber, -4),
                'account_name' => $resolved['account_name'],
                'verified_at' => now(),
                // A different account means a new recipient at every gateway.
                'recipients' => null,
                'payouts_allowed_from' => $changing ? now()->addHours((int) $this->settings->get('payouts.cooling_off_hours', 24)) : null,
            ]);
            if ($changing) {
                $account->version++;
            }
            $account->save();

            Audit::record($changing ? 'payout_account.changed' : 'payout_account.added', $account, old: $old, new: $account->snapshot(), actor: $seller);

            return $account;
        });

        try {
            $this->otp->notify($seller->phone, 'sms.payout_account_changed', $seller->locale);
        } catch (\Throwable $e) {
            // The change stands; failing to send the notice must not undo it.
            Log::warning('Payout account notice not sent.', ['user' => $seller->getKey(), 'error' => $e->getMessage()]);
        }

        return $account;
    }

    /**
     * @return array{account_name: string, bank_name: string}
     */
    private function resolve(string $bankCode, string $accountNumber): array
    {
        $gateway = $this->gateways->gateway();
        $banks = $this->banks();
        if (! isset($banks[$bankCode])) {
            throw ApiException::field('bank_unknown', 'bank_code');
        }

        try {
            $resolved = $gateway->resolveAccount($bankCode, $accountNumber);
        } catch (GatewayRejected) {
            throw ApiException::field('bank_account_not_found', 'account_number');
        } catch (GatewayUnavailable $e) {
            report($e);
            throw new ApiException('bank_lookup_unavailable', 503, retryable: true);
        }

        return ['account_name' => $resolved->accountName, 'bank_name' => $banks[$bankCode]];
    }

    /**
     * Banks a payout can go to, cached for a day.
     *
     * @return array<string, string>
     */
    public function banks(): array
    {
        try {
            return Cache::remember('payouts:banks:paystack', now()->addDay(), fn () => $this->gateways->gateway()->banks());
        } catch (GatewayUnavailable $e) {
            report($e);
            throw new ApiException('payment_gateway_unavailable', 503, retryable: true);
        }
    }

    private function lookupKey(User $seller, string $bankCode, string $accountNumber): string
    {
        return 'payouts:lookup:'.$seller->getKey().':'.hash('sha256', $bankCode.'|'.$accountNumber);
    }

    private function ensureSeller(User $seller): void
    {
        if (! $seller->hasCapability(Capability::Vendor) && ! $seller->hasCapability(Capability::Provider)) {
            throw new ApiException('capability_required', 403, data: ['capability' => Capability::Vendor->value]);
        }
    }
}
