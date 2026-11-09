<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Services\PublicMedia;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Checkout;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * "Buy with protection": records what the buyer agreed to (ORD01) and leaves the order
 * awaiting payment. Nothing is charged here; PayForOrder opens the gateway's checkout.
 */
class PlaceOrder
{
    private const NUMBER_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly Checkout $checkout,
        private readonly ContentGuard $guard,
    ) {}

    /**
     * @param  array{listing_id: string, quantity: int, fulfilment_method: 'pickup'|'delivery', delivery?: array{location_id?: int|null, address?: string|null, note?: string|null}|null, client_id?: string|null}  $input
     */
    public function handle(User $buyer, array $input): Order
    {
        $clientId = $input['client_id'] ?? null;
        if ($clientId !== null && ($existing = $this->existing($buyer, $clientId))) {
            return $existing;
        }

        $terms = $this->checkout->terms();
        $listing = $this->checkout->listing($buyer, $input['listing_id']);
        $quote = $this->checkout->quote($listing, (int) $input['quantity'], $input['fulfilment_method']);
        $delivery = $quote['fulfilment_method'] === 'delivery' ? $this->delivery($input['delivery'] ?? []) : null;

        $order = new Order;
        $order->forceFill([
            'number' => $this->number(),
            'client_id' => $clientId,
            'buyer_id' => $buyer->getKey(),
            'seller_id' => $listing->seller_id,
            'listing_id' => $listing->id,
            'kind' => $listing->kind,
            'title' => $listing->title,
            'snapshot' => [
                'listing_version' => $listing->version,
                'description' => mb_strimwidth($listing->description, 0, 500, '…'),
                'category' => $listing->category->name,
                'location' => $listing->location?->name,
                'seller_name' => $listing->sellerProfile()?->display_name ?? $listing->seller->publicName(),
                'thumb' => $this->thumb($listing),
                'terms_version' => $terms->version,
                // The seller's approved returns policy, as it was when the buyer paid (ORD01).
                'refund_policy' => $listing->approvedRefundTerms(),
            ],
            'quantity' => $quote['quantity'],
            'unit_price_kobo' => $quote['unit_price_kobo'],
            'subtotal_kobo' => $quote['subtotal_kobo'],
            'delivery_fee_kobo' => $quote['delivery_fee_kobo'],
            'buyer_fee_kobo' => $quote['buyer_fee_kobo'],
            'total_kobo' => $quote['total_kobo'],
            'commission_kobo' => $this->checkout->commissionFor($quote['subtotal_kobo']),
            'currency' => $quote['currency'],
            'fulfilment_method' => $quote['fulfilment_method'],
            'delivery_location_id' => $delivery['location_id'] ?? null,
            'delivery_details' => $delivery === null ? null : ['address' => $delivery['address'], 'note' => $delivery['note']],
            'terms_version_id' => $terms->id,
        ]);

        try {
            return DB::transaction(function () use ($order, $buyer) {
                $order->save();
                $order->logEvent('fulfilment', null, FulfilmentState::AwaitingPayment->value, 'buyer', $buyer->getKey());

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same tap sent twice at once: return the order that won.
            return ($clientId !== null ? $this->existing($buyer, $clientId) : null) ?? throw $e;
        }
    }

    /**
     * Address and instructions go only to the seller, after payment. Phone numbers, bank
     * details and links are still refused: the conversation stays on WHY ME (ORD03, SAF01).
     *
     * @param  array{location_id?: int|null, address?: string|null, note?: string|null}  $input
     * @return array{location_id: int, address: string, note: string|null}
     */
    private function delivery(array $input): array
    {
        $address = trim((string) ($input['address'] ?? ''));
        $note = trim((string) ($input['note'] ?? '')) ?: null;

        $scan = $this->guard->scanFields(['delivery.address' => $address, 'delivery.note' => $note ?? '']);
        if ($scan->isBlocked()) {
            throw new ApiException('content_blocked', 422, fields: ['delivery.note' => [__('errors.content_blocked')]], data: ['reasons' => $scan->reasons]);
        }

        return ['location_id' => (int) $input['location_id'], 'address' => $address, 'note' => $note];
    }

    private function thumb(Listing $listing): ?string
    {
        $photo = $listing->photos->first(fn ($upload) => $upload->approved_at !== null);

        return $photo ? (PublicMedia::make()->urls($listing, $photo)['thumb'] ?? null) : null;
    }

    private function existing(User $buyer, string $clientId): ?Order
    {
        return Order::where('buyer_id', $buyer->getKey())->where('client_id', $clientId)->first();
    }

    /** WM- and eight characters people can read out over the phone (no 0/O, 1/I/L). */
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
