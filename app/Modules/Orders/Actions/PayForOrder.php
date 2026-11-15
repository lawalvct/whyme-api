<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Checkout;
use App\Modules\Payments\Actions\StartCheckout;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\ServiceRequest;

/**
 * Opens the gateway's checkout for an unpaid order. The amount is the order's own total;
 * an earlier attempt is checked first, so tapping Pay again never starts a second charge.
 */
class PayForOrder
{
    public function __construct(
        private readonly Checkout $checkout,
        private readonly StartCheckout $startCheckout,
    ) {}

    public function handle(User $buyer, Order $order, string $gateway): PaymentIntent
    {
        if ($order->buyer_id !== $buyer->getKey()) {
            throw new ApiException('not_found', 404);
        }
        if ($order->fulfilment_state === FulfilmentState::Cancelled) {
            throw new ApiException('order_cancelled', 409);
        }
        if ($order->fulfilment_state !== FulfilmentState::AwaitingPayment || $order->paid_at !== null) {
            throw new ApiException('order_already_paid', 409);
        }

        $this->checkout->terms();

        if ($order->service_request_id !== null) {
            $serviceRequest = ServiceRequest::find($order->service_request_id);
            if ($serviceRequest === null || in_array($serviceRequest->status, [RequestStatus::Cancelled, RequestStatus::Declined, RequestStatus::Rejected], true)) {
                throw new ApiException('order_cancelled', 409);
            }
        } else {
            // Still for sale, and still enough left: a listing taken down or sold out since
            // the order was placed can't be paid for.
            $listing = Listing::published()->find($order->listing_id);
            if ($listing === null) {
                throw new ApiException('listing_unavailable', 409);
            }
            if ($listing->quantity !== null && $listing->quantity < $order->quantity) {
                throw new ApiException('not_enough_stock', 409, data: ['available_quantity' => $listing->quantity]);
            }
        }

        return $this->startCheckout->handle(
            payer: $buyer,
            payableType: 'order',
            payableId: $order->getKey(),
            amountKobo: $order->total_kobo,
            callbackUrl: config('whyme.payments.web_url').'/orders/'.$order->getKey(),
            gateway: $gateway,
        );
    }
}
