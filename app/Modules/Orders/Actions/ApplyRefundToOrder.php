<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\TracksRefunds;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\Refund;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * What a refund does to its order (PAY08, DSP05, docs/01 §8.5). Runs inside the refund's
 * transaction with the order row locked, so a refund and a release can't both take the
 * same money (STA02, STA04).
 */
class ApplyRefundToOrder implements TracksRefunds
{
    /** Money WHY ME still holds for the buyer: a refund can come only from here. */
    private const REFUNDABLE = [FundsState::Held, FundsState::RefundReserved, FundsState::ReleaseEligible];

    public function __construct(
        private readonly PostTransaction $ledger,
        private readonly Balances $balances,
    ) {}

    public function refundRequested(Refund $refund): void
    {
        $order = $this->lock($refund);

        if ($order->hasActiveDispute()) {
            // Decide the dispute first: it says who gets the money.
            throw new ApiException('dispute_open', 409);
        }
        if (! in_array($order->funds_state, self::REFUNDABLE, true)) {
            throw new ApiException('refund_not_allowed', 409);
        }
        $held = $this->balances->held($order->getKey()) - $this->inFlight($order, except: $refund);
        if ($refund->amount_kobo > $held) {
            throw ApiException::field('refund_amount_invalid', 'amount_kobo');
        }

        if ($order->funds_state !== FundsState::RefundReserved) {
            $order->transition(FundsState::RefundReserved, 'admin', (string) $refund->approved_by, data: $this->data($refund));
        }
        $order->logEvent('refund', null, 'requested', 'admin', (string) $refund->approved_by, data: $this->data($refund));
        $this->save($order);
    }

    public function refunded(Refund $refund): void
    {
        $order = $this->lock($refund);

        // The gateway sent the buyer's money back out of its balance (§8.5), less its checkout fee
        // share, which Paystack keeps and the buyer bears (DEC09): that part of WHY ME's fee
        // expense is recovered from the buyer's money.
        $this->ledger->handle(
            kind: 'refund',
            key: 'refund:'.$refund->getKey(),
            lines: [
                Accounts::CUSTOMER_FUNDS_HELD => $refund->amount_kobo,
                Accounts::gatewayBalance($refund->gateway) => -$refund->toBuyerKobo(),
                Accounts::PROCESSING_FEES => -$refund->fee_kobo,
            ],
            orderId: $order->getKey(),
            paymentIntentId: $refund->payment_intent_id,
            memo: "Refund to buyer for order {$order->number}",
            currency: $refund->currency,
        );
        $order->logEvent('refund', 'requested', 'succeeded', 'system', data: $this->data($refund));

        if ($this->inFlight($order, except: $refund) === 0) {
            $left = $this->balances->held($order->getKey());
            if ($left <= 0) {
                $order->transition(FundsState::Refunded, 'system', data: $this->data($refund));
                $order->attention = null;
            } elseif ($order->fulfilment_state === FulfilmentState::Completed) {
                // A partial refund on a delivered order: the rest can go to the seller.
                $order->transition(FundsState::ReleaseEligible, 'system', data: $this->data($refund) + ['left_kobo' => $left]);
                $order->attention = null;
            } else {
                // Money is left on an order that wasn't delivered: staff decide what happens to it.
                $order->transition(FundsState::Held, 'system', data: $this->data($refund) + ['left_kobo' => $left]);
                $order->attention = 'refund_due';
            }
        }

        $this->save($order);
    }

    public function refundFailed(Refund $refund): void
    {
        $order = $this->lock($refund);
        $order->logEvent('refund', 'requested', 'failed', 'system', data: $this->data($refund) + ['failure' => $refund->failure_reason]);
        if ($this->inFlight($order, except: $refund) === 0 && $order->funds_state === FundsState::RefundReserved) {
            // The money is back in the gateway balance: still held for the buyer until staff act.
            $order->transition(FundsState::Held, 'system', data: $this->data($refund));
        }
        $order->attention = 'refund_failed';
        $this->save($order);
    }

    public function refundNeedsAttention(Refund $refund): void
    {
        $order = $this->lock($refund);
        $order->logEvent('refund', 'requested', 'needs_attention', 'system', data: $this->data($refund));
        // Paystack needs the buyer's bank account to finish (retry from its dashboard for now).
        $order->attention = 'refund_needs_details';
        $this->save($order);
    }

    /** Refunds on this order the gateway hasn't finished, apart from the one being handled. */
    private function inFlight(Order $order, Refund $except): int
    {
        return (int) Refund::forPayable('order', $order->getKey())
            ->whereKeyNot($except->getKey())
            ->whereIn('state', [RefundState::Requested, RefundState::Processing, RefundState::NeedsAttention])
            ->sum('amount_kobo');
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Refund $refund): array
    {
        return ['refund_id' => $refund->getKey(), 'amount_kobo' => $refund->amount_kobo];
    }

    private function lock(Refund $refund): Order
    {
        return Order::whereKey($refund->payable_id)->lockForUpdate()->firstOrFail();
    }

    private function save(Order $order): void
    {
        $order->version++;
        $order->save();
        OrderUpdated::dispatch($order);
    }
}
