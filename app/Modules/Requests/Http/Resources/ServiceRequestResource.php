<?php

namespace App\Modules\Requests\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use App\Modules\Requests\Models\Quote;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Requests\Models\ServiceRequestEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A service request as the customer or the provider sees it (REQ01–REQ03).
 *
 * Phone numbers and email addresses are never included (COM01). Both the time
 * the customer created the request offline (`client_created_at`) and when the
 * server received it (`submitted_at`) are returned separately (REQ03).
 *
 * @mixin ServiceRequest
 */
class ServiceRequestResource extends JsonResource
{
    public const WITH = [
        'customer',
        'provider',
        'providerProfiles',
        'listing',
        'profile',
        'category',
        'location',
        'photos',
        'quotes',
        'order.latestPayment',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $request->user();
        $role = $viewer !== null ? $this->roleOf($viewer) : 'customer';
        $urls = MediaUrls::make();

        /** @var list<array{id: string, width: int|null, height: int|null, urls: array{large: string|null, medium: string|null, thumb: string|null}}> $photos */
        $photos = $this->relationLoaded('photos')
            ? $this->photos->map(fn (Upload $photo) => [
                'id' => $photo->id,
                'width' => $photo->width,
                'height' => $photo->height,
                'urls' => $urls->signedSet($photo),
            ])->values()->all()
            : [];

        /** @var list<array{id: string, version: int, amount_kobo: int, currency: string, scope: string, estimated_days: int|null, status: 'sent'|'superseded'|'accepted'|'rejected', rejection_note: string|null, sent_at: string|null, accepted_at: string|null, rejected_at: string|null, superseded_at: string|null}> $quotes */
        $quotes = $this->relationLoaded('quotes')
            ? $this->quotes->map(fn (Quote $quote) => [
                'id' => $quote->id,
                'version' => $quote->version,
                'amount_kobo' => $quote->amount_kobo,
                'currency' => $quote->currency,
                'scope' => $quote->scope,
                'estimated_days' => $quote->estimated_days,
                'status' => $quote->status->value,
                'rejection_note' => $quote->rejection_note,
                'sent_at' => $quote->sent_at?->toIso8601String(),
                'accepted_at' => $quote->accepted_at?->toIso8601String(),
                'rejected_at' => $quote->rejected_at?->toIso8601String(),
                'superseded_at' => $quote->superseded_at?->toIso8601String(),
            ])->values()->all()
            : [];

        $latestQuote = $quotes !== [] ? $quotes[array_key_last($quotes)] : null;

        /** @var array{id: string, number: string, total_kobo: int, fulfilment_state: string, funds_state: string, paid_at: string|null, payment_state: string|null}|null $orderSummary */
        $orderSummary = $this->relationLoaded('order') && $this->order !== null ? [
            'id' => $this->order->id,
            'number' => $this->order->number,
            'total_kobo' => $this->order->total_kobo,
            'fulfilment_state' => $this->order->fulfilment_state->value,
            'funds_state' => $this->order->funds_state->value,
            'paid_at' => $this->order->paid_at?->toIso8601String(),
            'payment_state' => $role === 'customer' && $this->order->relationLoaded('latestPayment')
                ? $this->order->latestPayment?->state->value
                : null,
        ] : null;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'client_id' => $this->client_id,
            'role' => $role ?? 'customer',
            'status' => $this->status->value,
            /** Why WHY ME refused a held request; shown only to the customer. */
            'rejection_reason' => $role === 'customer' ? $this->rejection_reason : null,
            'title' => $this->title,
            'description' => $this->description,
            'category' => [
                'id' => $this->category_id,
                'slug' => $this->category?->slug,
                'name' => $this->category?->label(),
            ],
            'location' => [
                'id' => $this->location_id,
                'name' => $this->location?->name,
            ],
            'listing' => $this->listing === null ? null : [
                'id' => $this->listing->id,
                'slug' => $this->listing->slug,
                'title' => $this->listing->title,
            ],
            'profile' => $this->profile === null ? null : [
                'id' => $this->profile->id,
                'slug' => $this->profile->slug,
                'display_name' => $this->profile->display_name,
            ],
            'other_party' => [
                'name' => $role === 'provider'
                    ? $this->customer->publicName()
                    : $this->providerDisplayName(),
            ],
            'preferred_date' => $this->preferred_date?->toDateString(),
            'preferred_time' => $this->preferred_time?->value,
            'budget_min_kobo' => $this->budget_min_kobo,
            'budget_max_kobo' => $this->budget_max_kobo,
            'currency' => $this->currency,
            'accepted_quote_id' => $this->accepted_quote_id,
            /** Snapshotted agreed price in kobo once the customer accepts a quote (ORD05). */
            'agreed_amount_kobo' => $this->agreed_amount_kobo,
            'agreed_scope' => $this->agreed_scope,
            'quote_accepted_at' => $this->quote_accepted_at?->toIso8601String(),
            'order_id' => $this->order_id,
            'order' => $orderSummary,
            'latest_quote' => $latestQuote,
            'quotes' => $quotes,
            'photos' => $photos,
            /** When the customer prepared it on their device (offline or online, REQ03). */
            'client_created_at' => $this->client_created_at?->toIso8601String(),
            /** When the server received and recorded it (REQ03). */
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'version' => $this->version,
            /** Status history, oldest first. Only on the single-request endpoints. */
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->map(fn (ServiceRequestEvent $e) => [
                    'to' => $e->to_state,
                    /** @var 'customer'|'provider'|'admin'|'system' */
                    'actor' => $e->actor_type,
                    'note' => in_array($e->actor_type, ['customer', 'provider'], true) ? $e->reason : null,
                    'quote_version' => isset($e->data['quote_version']) ? (int) $e->data['quote_version'] : null,
                    'amount_kobo' => isset($e->data['amount_kobo']) ? (int) $e->data['amount_kobo'] : null,
                    'order_id' => isset($e->data['order_id']) ? (string) $e->data['order_id'] : null,
                    'order_number' => isset($e->data['order_number']) ? (string) $e->data['order_number'] : null,
                    'at' => $e->created_at?->toIso8601String(),
                ])->values()->all()),
        ];
    }
}
