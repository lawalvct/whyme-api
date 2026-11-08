<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Gives the payer a gateway checkout page for something (PAY01, PAY06).
 *
 * An earlier open attempt is always checked with the gateway first: if it was paid, that
 * is the answer; if it is still waiting, the same page is handed back. A new attempt (and
 * a new gateway reference) starts only when the old one can no longer be paid, so one
 * order can't be charged twice by tapping Pay again.
 */
class StartCheckout
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly CheckCollection $check,
    ) {}

    public function handle(User $payer, string $payableType, string $payableId, int $amountKobo, string $callbackUrl, string $gateway): PaymentIntent
    {
        $open = PaymentIntent::forPayable($payableType, $payableId)
            ->whereIn('state', [PaymentState::AwaitingPayment, PaymentState::PendingVerification, PaymentState::Unknown])
            ->latest('id')
            ->first();

        if ($open) {
            $open = $this->check->handle($open, 'checkout');
            $reusable = $open->state === PaymentState::AwaitingPayment && $open->checkout_url
                && $open->amount_kobo === $amountKobo && $open->gateway === $gateway;

            // Paid, being paid (bank transfer in progress) or still open: no second charge.
            if ($reusable || in_array($open->state, [PaymentState::Succeeded, PaymentState::PendingVerification], true)) {
                return $open;
            }
            if ($open->state->isOpen()) {
                $this->supersede($open);
            }
        }

        $intent = PaymentIntent::create([
            'payable_type' => $payableType, 'payable_id' => $payableId, 'payer_id' => $payer->getKey(),
            'gateway' => $gateway, 'amount_kobo' => $amountKobo, 'currency' => 'NGN',
        ]);
        $intent->events()->create(['to_state' => PaymentState::Created->value, 'source' => 'checkout', 'created_at' => now()]);

        try {
            $session = $this->gateways->gateway($gateway)->initializeCheckout($intent, $this->email($payer), $callbackUrl);
        } catch (GatewayUnavailable $e) {
            report($e);
            // The gateway may or may not have created the transaction: reconciliation finds out.
            $intent->next_check_at = now()->addMinutes(2);
            $intent->transitionTo(PaymentState::Unknown, 'checkout', ['error' => 'initialize_failed']);

            throw new ApiException('payment_gateway_unavailable', 503, retryable: true);
        }

        $intent->checkout_url = $session->url;
        $intent->access_code = $session->accessCode;
        $intent->next_check_at = now()->addMinutes(2);
        $intent->transitionTo(PaymentState::AwaitingPayment, 'checkout');

        return $intent;
    }

    /** An open attempt that can't be reused (different amount or gateway) is closed first. */
    private function supersede(PaymentIntent $open): void
    {
        DB::transaction(function () use ($open) {
            $locked = PaymentIntent::whereKey($open->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->state->isOpen()) {
                $locked->next_check_at = null;
                $locked->transitionTo(PaymentState::Cancelled, 'checkout', ['reason' => 'superseded']);
            }
        });
    }

    /**
     * Gateways need an email. Phone-only buyers get an address on WHY ME's own domain,
     * built from their account ID (never their phone number).
     */
    private function email(User $payer): string
    {
        return $payer->email ?: strtolower($payer->getKey()).'@'.config('whyme.payments.fallback_email_domain');
    }
}
