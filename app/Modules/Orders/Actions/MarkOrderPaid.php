<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Actions\TakeStock;
use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\CollectsPayments;
use App\Modules\Payments\Contracts\FlagsPaymentProblems;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Events\ServiceRequestUpdated;
use App\Modules\Requests\Models\ServiceRequest;

/**
 * A verified payment for an order (docs/01 §8.4): in the same transaction that marks the
 * payment succeeded, the ledger records the money as held for the buyer, the order becomes
 * paid with funds held, and the stock goes down. Runs once per payment intent.
 *
 * Money is never ignored: a second payment for an already-paid order, or a payment that
 * lands after the order was cancelled, is still recorded as held and flagged for staff,
 * who refund it (DSP05, DSP06).
 *
 * It also puts payment problems in the staff queue (attention): a payment the gateway still
 * hadn't settled when the automatic checks stopped, or one finance must look at.
 */
class MarkOrderPaid implements CollectsPayments, FlagsPaymentProblems
{
    /** The flag for a payment still unresolved when the checks stopped. Only this handler clears it. */
    private const UNRESOLVED = 'payment_unresolved';

    public function __construct(
        private readonly PostTransaction $ledger,
        private readonly TakeStock $takeStock,
    ) {}

    public function collected(PaymentIntent $intent): void
    {
        $order = Order::whereKey($intent->payable_id)->lockForUpdate()->firstOrFail();
        if ($order->attention === self::UNRESOLVED) {
            // The late answer arrived: nothing left for staff to chase.
            $order->attention = null;
            $order->logEvent('attention', self::UNRESOLVED, 'cleared', 'system', data: ['payment_intent_id' => $intent->getKey()]);
        }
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

            $serviceRequest = null;
            if ($order->service_request_id !== null) {
                $serviceRequest = ServiceRequest::whereKey($order->service_request_id)->lockForUpdate()->first();
                if ($serviceRequest !== null) {
                    if (in_array($serviceRequest->status, [RequestStatus::Accepted, RequestStatus::InProgress, RequestStatus::CompletionSubmitted], true)) {
                        $order->transition(FulfilmentState::Accepted, 'seller', $order->seller_id, data: ['action' => 'accept']);
                    }
                    if (in_array($serviceRequest->status, [RequestStatus::InProgress, RequestStatus::CompletionSubmitted], true)) {
                        $order->transition(FulfilmentState::Dispatched, 'seller', $order->seller_id, data: ['action' => 'dispatch']);
                    }
                    if ($serviceRequest->status === RequestStatus::CompletionSubmitted) {
                        $order->transition(FulfilmentState::CompletionSubmitted, 'seller', $order->seller_id, data: ['action' => 'complete']);
                    }

                    $serviceRequest->logEvent(
                        $serviceRequest->status->value,
                        'paid',
                        'customer',
                        $order->buyer_id,
                        null,
                        [
                            'order_id' => $order->getKey(),
                            'order_number' => $order->number,
                            'amount_kobo' => $paid,
                        ],
                    );
                    $serviceRequest->version++;
                    $serviceRequest->save();
                }
            }

            $order->version++;
            $order->save();

            if ($order->kind === ListingKind::Product && $order->listing_id !== null && ! $this->takeStock->handle($order->listing_id, $order->quantity)) {
                // Sold out between checkout and payment: the seller and staff sort it out (refund if needed).
                $this->flag($order, 'stock_short', ['quantity' => $order->quantity]);
            }

            if ($serviceRequest !== null) {
                ServiceRequestUpdated::dispatch($serviceRequest);
            }
        }

        OrderUpdated::dispatch($order);
    }

    public function paymentNeedsStaff(PaymentIntent $intent, string $reason): void
    {
        $order = Order::whereKey($intent->payable_id)->lockForUpdate()->first();
        if ($order === null || $order->attention === $reason) {
            return;
        }
        $data = ['payment_intent_id' => $intent->getKey(), 'gateway' => $intent->gateway, 'payment_state' => $intent->state->value];
        if ($order->attention !== null && $order->attention !== self::UNRESOLVED) {
            // Already waiting for staff for another reason: keep that, and record this one too.
            $order->logEvent('attention', $order->attention, $reason, 'system', data: $data);

            return;
        }

        $this->flag($order, $reason, $data);
        OrderUpdated::dispatch($order);
    }

    public function paymentSettled(PaymentIntent $intent): void
    {
        $order = Order::whereKey($intent->payable_id)->lockForUpdate()->first();
        if ($order === null || $order->attention !== self::UNRESOLVED) {
            return;
        }

        $order->attention = null;
        $order->version++;
        $order->save();
        $order->logEvent('attention', self::UNRESOLVED, 'cleared', 'system', data: ['payment_intent_id' => $intent->getKey(), 'payment_state' => $intent->state->value]);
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
