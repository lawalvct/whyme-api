<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Contracts\FlagsPaymentProblems;
use App\Modules\Payments\Data\CollectionResult;
use App\Modules\Payments\Enums\CollectionStatus;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payments\Services\Payables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the gateway what happened to an open payment and applies the answer (PAY04, PAY07).
 * Used by the buyer's return, webhooks and reconciliation alike, so the same rules decide.
 *
 * A success is applied only when the amount and currency match the intent, and the
 * payable's handler (e.g. the order) runs in the same transaction, once.
 *
 * Automatic checks stop after `whyme.payments.reconcile_hours`. A payment the gateway still
 * calls pending then (or that we couldn't check) is shown to staff instead of being left
 * alone; it stays open, so a late webhook or a staff check can still apply it (G06).
 */
class CheckCollection
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly Payables $payables,
    ) {}

    /**
     * @param  'checkout'|'return'|'webhook'|'reconcile'|'staff'  $source
     */
    public function handle(PaymentIntent $intent, string $source): PaymentIntent
    {
        if (! $intent->state->isOpen() || $intent->state === PaymentState::Created) {
            return $intent;
        }

        // Ask the gateway before taking any lock: never hold a row lock across a network call.
        try {
            $result = $this->gateways->gateway($intent->gateway)->verifyCollection($intent->getKey());
        } catch (GatewayUnavailable $e) {
            Log::warning('Payment check failed; will retry.', ['payment_intent' => $intent->getKey(), 'error' => $e->getMessage()]);

            return DB::transaction(function () use ($intent) {
                $locked = $this->lock($intent);
                if ($locked->state->isOpen()) {
                    $this->scheduleNext($locked);
                    $locked->save();
                    $this->afterCheck($locked);
                }

                return $locked;
            });
        }

        return DB::transaction(function () use ($intent, $result, $source) {
            $locked = $this->lock($intent);
            if (! $locked->state->isOpen()) {
                return $locked; // another check (webhook, return, reconciliation) got there first
            }

            $this->apply($locked, $result, $source);
            $this->afterCheck($locked);

            return $locked;
        });
    }

    private function apply(PaymentIntent $intent, CollectionResult $result, string $source): void
    {
        $intent->last_checked_at = now();
        $intent->check_attempts++;

        switch ($result->status) {
            case CollectionStatus::Succeeded:
                $this->succeeded($intent, $result, $source);
                break;

            case CollectionStatus::Failed:
                $this->record($intent, $result);
                $intent->next_check_at = null;
                $intent->transitionTo(PaymentState::Failed, $source, $result->summary());
                break;

            case CollectionStatus::Reversed:
                $this->record($intent, $result);
                $intent->next_check_at = null;
                $intent->transitionTo(PaymentState::ReconciliationRequired, $source, ['reason' => 'reversed'] + $result->summary());
                $this->problems($intent)?->paymentNeedsStaff($intent, 'payment_reversed');
                break;

            case CollectionStatus::Pending:
                $this->scheduleNext($intent);
                $intent->state === PaymentState::PendingVerification
                    ? $intent->save()
                    : $intent->transitionTo(PaymentState::PendingVerification, $source, $result->summary());
                break;

            case CollectionStatus::Abandoned:
                $this->scheduleNext($intent);
                $intent->state === PaymentState::AwaitingPayment
                    ? $intent->save()
                    : $intent->transitionTo(PaymentState::AwaitingPayment, $source, $result->summary());
                break;

            case CollectionStatus::NotFound:
                // The gateway never created this transaction (e.g. our checkout call timed out
                // before it got there): nothing can be paid on it.
                if ($intent->state === PaymentState::Unknown) {
                    $intent->next_check_at = null;
                    $intent->transitionTo(PaymentState::Cancelled, $source, ['reason' => 'not_found_at_gateway']);
                } else {
                    $this->scheduleNext($intent);
                    $intent->save();
                }
                break;
        }
    }

    private function succeeded(PaymentIntent $intent, CollectionResult $result, string $source): void
    {
        $this->record($intent, $result);
        $intent->next_check_at = null;

        if ($result->amountKobo !== $intent->amount_kobo || strtoupper((string) $result->currency) !== $intent->currency) {
            // Money arrived, but not what we asked for. Never apply it to the order as if it
            // matched: finance reviews it (PAY04, FIN09).
            Log::warning('Payment amount mismatch.', ['payment_intent' => $intent->getKey()] + $result->summary());
            $intent->transitionTo(PaymentState::ReconciliationRequired, $source, ['reason' => 'amount_mismatch'] + $result->summary());
            $this->problems($intent)?->paymentNeedsStaff($intent, 'payment_mismatch');

            return;
        }

        $intent->succeeded_at = $result->paidAt ?? now();
        $intent->transitionTo(PaymentState::Succeeded, $source, $result->summary());

        $this->payables->handler($intent->payable_type)->collected($intent);
    }

    private function record(PaymentIntent $intent, CollectionResult $result): void
    {
        $intent->paid_amount_kobo = $result->amountKobo;
        $intent->fees_kobo = $result->feesKobo;
        $intent->channel = $result->channel;
        $intent->gateway_transaction_id = $result->transactionId;
        $intent->gateway_response = $result->gatewayResponse;
    }

    /**
     * Backs off (2, 4, 8 … up to 60 minutes) and stops once the reconcile window has passed.
     */
    private function scheduleNext(PaymentIntent $intent): void
    {
        $intent->last_checked_at = now();
        if ($this->windowOver($intent)) {
            $intent->next_check_at = null;

            return;
        }

        $minutes = min(60, 2 ** min(6, max(1, $intent->check_attempts)));
        $intent->next_check_at = now()->addMinutes($minutes);
    }

    /**
     * Once the automatic checks have stopped: a payment still without a final answer goes to
     * staff; one that has since failed or been cancelled clears that flag. (A success clears
     * it when the order is marked paid.)
     */
    private function afterCheck(PaymentIntent $intent): void
    {
        $handler = $this->problems($intent);
        if ($handler === null || ! $this->windowOver($intent)) {
            return;
        }

        if (in_array($intent->state, [PaymentState::PendingVerification, PaymentState::Unknown], true)) {
            $handler->paymentNeedsStaff($intent, 'payment_unresolved');
        } elseif (in_array($intent->state, [PaymentState::Failed, PaymentState::Cancelled], true)) {
            $handler->paymentSettled($intent);
        }
    }

    private function windowOver(PaymentIntent $intent): bool
    {
        return $intent->created_at->lt(now()->subHours(config('whyme.payments.reconcile_hours')));
    }

    private function problems(PaymentIntent $intent): ?FlagsPaymentProblems
    {
        $handler = $this->payables->handler($intent->payable_type);

        return $handler instanceof FlagsPaymentProblems ? $handler : null;
    }

    private function lock(PaymentIntent $intent): PaymentIntent
    {
        return PaymentIntent::whereKey($intent->getKey())->lockForUpdate()->firstOrFail();
    }
}
