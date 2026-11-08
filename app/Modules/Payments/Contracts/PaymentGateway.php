<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Data\CheckoutSession;
use App\Modules\Payments\Data\CollectionResult;
use App\Modules\Payments\Data\GatewayEvent;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Http\Request;

/**
 * One driver per gateway (docs/01 §8.2). This is the collection half; refunds,
 * account lookup, transfers and balance arrive with payouts.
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
     * Checks the webhook's signature and reads it.
     *
     * @throws InvalidWebhook
     */
    public function parseWebhook(Request $request): GatewayEvent;
}
