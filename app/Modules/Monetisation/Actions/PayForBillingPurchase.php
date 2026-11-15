<?php

namespace App\Modules\Monetisation\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Payments\Actions\StartCheckout;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * Opens gateway checkout for a digital feature purchase on the website Business Center (PAY03, AT43).
 */
class PayForBillingPurchase
{
    public function __construct(private readonly StartCheckout $startCheckout) {}

    public function handle(User $payer, BillingPurchase $purchase, string $gateway = 'paystack'): PaymentIntent
    {
        if ($purchase->user_id !== $payer->getKey()) {
            throw new ApiException('not_found', 404);
        }
        if ($purchase->status === BillingPurchase::STATUS_CANCELLED) {
            throw new ApiException('purchase_cancelled', 409);
        }
        if ($purchase->status === BillingPurchase::STATUS_PAID || $purchase->paid_at !== null) {
            throw new ApiException('purchase_already_paid', 409);
        }

        return $this->startCheckout->handle(
            payer: $payer,
            payableType: 'billing_purchase',
            payableId: $purchase->getKey(),
            amountKobo: $purchase->amount_kobo,
            callbackUrl: config('whyme.payments.web_url').'/sell/billing?purchase='.$purchase->getKey(),
            gateway: $gateway,
        );
    }
}
