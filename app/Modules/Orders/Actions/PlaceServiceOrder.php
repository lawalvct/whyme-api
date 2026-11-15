<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Checkout;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/**
 * Creates or retrieves the protected service order (`kind = service`) for an agreed
 * service request quote (ORD05, JRN02).
 *
 * The agreed quote amount and scope are snapshotted onto the order so the customer
 * pays into WHY ME protection and the money stays held until the customer confirms
 * the service is completed and WHY ME approves release.
 */
class PlaceServiceOrder
{
    private const NUMBER_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private readonly Checkout $checkout) {}

    /**
     * Called inside `AcceptServiceQuote`'s transaction when the customer accepts a quote.
     * Creates the linked `Order` immediately if buyer terms exist on the platform.
     */
    public function createOnQuoteAccepted(ServiceRequest $serviceRequest, Quote $quote): ?Order
    {
        if ($serviceRequest->order_id !== null) {
            $existing = Order::find($serviceRequest->order_id);
            if ($existing !== null && $existing->fulfilment_state !== FulfilmentState::Cancelled) {
                return $existing;
            }
        }

        $terms = TermsVersion::published()
            ->where('type', TermsVersion::TYPE_BUYER)
            ->whereIn('locale', array_unique([App::getLocale(), 'en']))
            ->orderByRaw('locale = ? desc', [App::getLocale()])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        if ($terms === null) {
            return null;
        }

        return $this->createOrder($serviceRequest, $quote, $terms);
    }

    /**
     * Ensures an active protected order exists for an agreed service request before opening Paystack checkout.
     */
    public function handle(User $customer, ServiceRequest $serviceRequest): Order
    {
        if ($serviceRequest->customer_id !== $customer->getKey()) {
            throw new ApiException('forbidden', 403);
        }
        if ($serviceRequest->accepted_quote_id === null || $serviceRequest->agreed_amount_kobo === null) {
            throw new ApiException('quote_not_accepted', 409);
        }
        if (in_array($serviceRequest->status, [RequestStatus::Cancelled, RequestStatus::Declined, RequestStatus::Rejected], true)) {
            throw new ApiException('order_cancelled', 409);
        }

        $terms = $this->checkout->terms();

        return DB::transaction(function () use ($serviceRequest, $terms) {
            $fresh = ServiceRequest::whereKey($serviceRequest->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->order_id !== null) {
                $existing = Order::whereKey($fresh->order_id)->lockForUpdate()->first();
                if ($existing !== null && $existing->fulfilment_state !== FulfilmentState::Cancelled) {
                    return $existing;
                }
            }

            /** @var Quote $quote */
            $quote = Quote::findOrFail($fresh->accepted_quote_id);

            return $this->createOrder($fresh, $quote, $terms);
        });
    }

    private function createOrder(ServiceRequest $serviceRequest, Quote $quote, TermsVersion $terms): Order
    {
        $serviceRequest->loadMissing(['provider', 'providerProfiles', 'profile', 'category', 'location']);

        $amountKobo = (int) $serviceRequest->agreed_amount_kobo;
        $scope = $serviceRequest->agreed_scope ?? $quote->scope;

        $order = new Order;
        $order->forceFill([
            'number' => $this->number(),
            'client_id' => null,
            'buyer_id' => $serviceRequest->customer_id,
            'seller_id' => $serviceRequest->provider_id,
            'listing_id' => $serviceRequest->listing_id,
            'service_request_id' => $serviceRequest->getKey(),
            'quote_id' => $quote->getKey(),
            'kind' => ListingKind::Service,
            'title' => $serviceRequest->title,
            'snapshot' => [
                'service_request_number' => $serviceRequest->number,
                'quote_version' => $quote->version,
                'agreed_scope' => $scope,
                'estimated_days' => $quote->estimated_days,
                'description' => mb_strimwidth($scope, 0, 500, '…'),
                'category' => $serviceRequest->category?->name ?? [],
                'location' => $serviceRequest->location?->name,
                'seller_name' => $serviceRequest->providerDisplayName(),
                'thumb' => null,
                'terms_version' => $terms->version,
                'refund_policy' => null,
            ],
            'quantity' => 1,
            'unit_price_kobo' => $amountKobo,
            'subtotal_kobo' => $amountKobo,
            'delivery_fee_kobo' => 0,
            'buyer_fee_kobo' => 0,
            'total_kobo' => $amountKobo,
            'commission_kobo' => $this->checkout->commissionFor($amountKobo),
            'currency' => $serviceRequest->currency,
            'fulfilment_method' => 'service',
            'delivery_location_id' => $serviceRequest->location_id,
            'delivery_details' => null,
            'terms_version_id' => $terms->id,
        ]);

        $order->save();
        $order->logEvent('fulfilment', null, FulfilmentState::AwaitingPayment->value, 'buyer', $serviceRequest->customer_id, null, [
            'service_request_id' => $serviceRequest->getKey(),
            'quote_id' => $quote->getKey(),
            'quote_version' => $quote->version,
        ]);

        $serviceRequest->order_id = $order->getKey();
        $serviceRequest->save();

        return $order;
    }

    private function number(): string
    {
        do {
            $number = 'WM-';
            for ($i = 0; $i < 8; $i++) {
                $number .= self::NUMBER_ALPHABET[random_int(0, strlen(self::NUMBER_ALPHABET) - 1)];
            }
        } while (Order::where('number', $number)->exists());

        return $number;
    }
}
