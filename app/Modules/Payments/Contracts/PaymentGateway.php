<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Data\CheckoutSession;
use App\Modules\Payments\Data\CollectionResult;
use App\Modules\Payments\Data\GatewayEvent;
use App\Modules\Payments\Data\RefundResult;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;

/**
 * One driver per gateway (docs/01 §8.2). Collections and refunds so far; account
 * lookup, transfers and balance arrive with payouts.
 */
interface PaymentGateway
{
    public function name(): string;

    /**
     * Opens the gateway's hosted checkout. The intent's ID is the reference.
     *
     * @throws GatewayUnavailable
     */
    public function initializeCheckout(PaymentIntent $intent, string $email, string $callbackUrl): CheckoutSession;

    /**
     * Asks the gateway what happened to a transaction. The only trusted source of "paid".
     *
     * @throws GatewayUnavailable
     */
    public function verifyCollection(string $reference): CollectionResult;

    /**
     * Refunds part or all of a collected payment, on the same transaction (DSP05). The refund's
     * ID is its reference, so sending it twice can't create two refunds.
     *
     * @throws GatewayUnavailable when the outcome is unknown (ask again with findRefund)
     * @throws GatewayRejected when the gateway refused it
     */
    public function refund(PaymentIntent $intent, Refund $refund): RefundResult;

    /**
     * What happened to a refund, by our reference.
     *
     * @throws GatewayUnavailable
     */
    public function findRefund(string $reference): RefundResult;

    /**
     * Checks the webhook's signature and reads it.
     *
     * @throws InvalidWebhook
     */
    public function parseWebhook(Request $request): GatewayEvent;
}
