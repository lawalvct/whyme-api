<?php

namespace App\Modules\Orders\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as the buyer or the seller sees it (ORD06). Each side's private financial
 * details stay hidden from the other: the buyer sees how they paid, the seller sees
 * what they will be owed. Phone numbers are never included.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $role = $this->roleOf($viewer);
        $snapshot = $this->snapshot ?? [];
        /** @var PaymentIntent|null $payment */
        $payment = $role === 'buyer' && $this->relationLoaded('latestPayment') ? $this->latestPayment : null;
        $details = $this->delivery_details;

        return [
            'id' => $this->id,
            'number' => $this->number,
            /** @var 'buyer'|'seller' */
            'role' => $role,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'listing_id' => $this->listing_id,
            'thumb' => $snapshot['thumb'] ?? null,
            'other_party' => [
                'name' => $role === 'seller' ? $this->buyer->publicName() : (string) ($snapshot['seller_name'] ?? $this->seller->publicName()),
            ],
            'quantity' => $this->quantity,
            'unit_price_kobo' => $this->unit_price_kobo,
            'subtotal_kobo' => $this->subtotal_kobo,
            'delivery_fee_kobo' => $this->delivery_fee_kobo,
            'buyer_fee_kobo' => $this->buyer_fee_kobo,
            'total_kobo' => $this->total_kobo,
            'currency' => $this->currency,
            /** What the seller is owed on release. Null for the buyer. */
            'seller_net_kobo' => $role === 'seller' ? $this->sellerNetKobo() : null,
            /** @var 'pickup'|'delivery' */
            'fulfilment_method' => $this->fulfilment_method,
            'delivery' => $this->fulfilment_method === 'delivery' && $details !== null ? [
                'area' => $this->deliveryLocation?->name,
                'address' => (string) ($details['address'] ?? ''),
                'note' => $details['note'] ?? null,
            ] : null,
            'fulfilment_state' => $this->fulfilment_state->value,
            'funds_state' => $this->funds_state->value,
            /** The buyer's latest payment attempt. Null for the seller. */
            'payment' => $payment === null ? null : [
                'state' => $payment->state->value,
                'gateway' => $payment->gateway,
                'channel' => $payment->channel,
                'reference' => $payment->id,
            ],
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'version' => $this->version,
            /** Status history, oldest first. Only on the single-order endpoints. */
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->filter(fn (OrderEvent $e) => in_array($e->domain, ['fulfilment', 'funds'], true))
                ->map(fn (OrderEvent $e) => [
                    'domain' => $e->domain,
                    'to' => $e->to_state,
                    'at' => $e->created_at?->toIso8601String(),
                ])->values()->all()),
        ];
    }
}
