<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Actions\TakeStock;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\CollectsPayments;
use App\Modules\Payments\Models\PaymentIntent;

/**
 * A verified payment for an order (docs/01 §8.4): in the same transaction that marks the
 * payment succeeded, the ledger records the money as held for the buyer, the order becomes
 * paid with funds held, and the stock goes down. Runs once per payment intent.
 *
 * Money is never ignored: a second payment for an already-paid order, or a payment that
 * lands after the order was cancelled, is still recorded as held and flagged for staff,
 * who refund it (DSP05, DSP06).
 */
class MarkOrderPaid implements CollectsPayments
{
    public function __construct(
        private readonly PostTransaction $ledger,
        private readonly TakeStock $takeStock,
    ) {}

    public function collected(PaymentIntent $intent): void
    {
        $order = Order::whereKey($intent->payable_id)->lockForUpdate()->firstOrFail();
        $paid = (int) $intent->paid_amount_kobo;
        $fees = (int) $intent->fees_kobo;

        // Debit what the gateway now holds for us and the fee it kept; credit money held for the buyer (§8.5).
        $this->ledger->handle(
            kind: 'collection',
            key: 'collection:'.$intent->getKey(),
            lines: [
                Accounts::gatewayBalance($intent->gateway) => $paid - $fees,
                Accounts::PROCESSING_FEES => $fees,
                Accounts::CUSTOMER_FUNDS_HELD => -$paid,
            ],
            orderId: $order->getKey(),
            paymentIntentId: $intent->getKey(),
            memo: "Order {$order->number} paid through {$intent->gateway}",
            currency: $intent->currency,
        );

        $payment = ['payment_intent_id' => $intent->getKey(), 'gateway' => $intent->gateway, 'amount_kobo' => $paid];

        if ($order->funds_state !== FundsState::AwaitingCollection) {
            $this->flag($order, 'duplicate_payment', $payment);
        } elseif ($order->fulfilment_state === FulfilmentState::Cancelled) {
            $order->transition(FundsState::Held, 'system', reason: 'paid_after_cancel', data: $payment);
            $this->flag($order, 'paid_after_cancel', $payment);
        } else {
            $order->transition(FundsState::Held, 'system', data: $payment);
            $order->transition(FulfilmentState::Paid, 'system', data: $payment);
            $order->paid_at = $intent->succeeded_at ?? now();
            $order->version++;
            $order->save();

            if ($order->listing_id !== null && ! $this->takeStock->handle($order->listing_id, $order->quantity)) {
                // Sold out between checkout and payment: the seller and staff sort it out (refund if needed).
                $this->flag($order, 'stock_short', ['quantity' => $order->quantity]);
            }
        }

        OrderUpdated::dispatch($order);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function flag(Order $order, string $attention, array $data): void
    {
        $order->attention = $attention;
        $order->version++;
        $order->save();
        $order->logEvent('attention', null, $attention, 'system', data: $data);
    }
}
