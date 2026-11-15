<?php

namespace App\Modules\Orders\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\ChangeOrderState;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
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
        $refunds = $this->relationLoaded('refunds') ? $this->refunds : collect();
        // Refunded or on its way back to the buyer: no longer the seller's.
        $refunded = (int) $refunds->filter(fn (Refund $r) => $r->state !== RefundState::Failed)->sum('amount_kobo');

        return [
            'id' => $this->id,
            'number' => $this->number,
            /** @var 'buyer'|'seller' */
            'role' => $role,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'listing_id' => $this->listing_id,
            'service_request_id' => $this->service_request_id,
            'service_request_number' => isset($snapshot['service_request_number']) ? (string) $snapshot['service_request_number'] : null,
            'agreed_scope' => isset($snapshot['agreed_scope']) ? (string) $snapshot['agreed_scope'] : null,
            'quote_version' => isset($snapshot['quote_version']) ? (int) $snapshot['quote_version'] : null,
            'thumb' => $snapshot['thumb'] ?? null,
            /** The seller's approved returns policy when the order was placed. Null: standard WHY ME protection only. */
            'refund_policy' => isset($snapshot['refund_policy']) && is_array($snapshot['refund_policy']) ? [
                'accepts_returns' => (bool) ($snapshot['refund_policy']['accepts_returns'] ?? false),
                'return_days' => isset($snapshot['refund_policy']['return_days']) ? (int) $snapshot['refund_policy']['return_days'] : null,
                'conditions' => isset($snapshot['refund_policy']['conditions']) ? (string) $snapshot['refund_policy']['conditions'] : null,
            ] : null,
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
            'seller_net_kobo' => $role === 'seller' ? $this->sellerNet($refunded) : null,
            /** @var 'pickup'|'delivery'|'service' */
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
            /** Money sent back to the buyer, newest first. A refund is done only when `state` is `succeeded`. */
            'refunds' => $refunds->map(fn (Refund $r) => [
                'id' => $r->id,
                'amount_kobo' => $r->amount_kobo,
                /** Paystack's checkout fee share, kept by Paystack and borne by the buyer. */
                'fee_kobo' => $r->fee_kobo,
                /** What reaches the buyer: amount less fee. */
                'to_buyer_kobo' => $r->toBuyerKobo(),
                'state' => $r->state->value,
                'note' => $r->customer_note,
                'requested_at' => $r->created_at?->toIso8601String(),
                'completed_at' => $r->completed_at?->toIso8601String(),
            ])->values()->all(),
            /** The seller's payout for this order: requested by the seller, or approved by WHY ME. Null for the buyer. */
            'payout' => $role === 'seller' && $this->relationLoaded('latestPayout') && $this->showPayout($this->latestPayout) ? [
                'state' => $this->latestPayout->state->value,
                'paid' => $this->latestPayout->state === PayoutState::Succeeded,
                'amount_kobo' => $this->latestPayout->amount_kobo,
                'bank_name' => (string) ($this->latestPayout->account_snapshot['bank_name'] ?? ''),
                'account_last4' => (string) ($this->latestPayout->account_snapshot['account_last4'] ?? ''),
                'requested_at' => $this->latestPayout->requested_at?->toIso8601String(),
                /** Why WHY ME declined the seller's request (state `cancelled`). */
                'declined_reason' => $this->latestPayout->state === PayoutState::Cancelled ? $this->latestPayout->failure_reason : null,
                'completed_at' => $this->latestPayout->completed_at?->toIso8601String(),
            ] : null,
            /** The newest "Report a problem" on this order, active or not. */
            'dispute' => $this->latestDispute === null ? null : [
                'id' => $this->latestDispute->id,
                'state' => $this->latestDispute->state->value,
                'active' => $this->latestDispute->state->isActive(),
                'outcome' => $this->latestDispute->outcome?->value,
            ],
            /** The buyer can report a problem: paid, money not yet released or refunded, nothing already open. */
            'can_report_problem' => $role === 'buyer'
                && $this->paid_at !== null
                && in_array($this->funds_state, [FundsState::Held, FundsState::ReleaseEligible], true)
                && ! ($this->latestDispute?->state->isActive() ?? false),
            'paid_at' => $this->paid_at?->toIso8601String(),
            /** When the buyer should confirm or report a problem by (set once the seller says it was delivered). Null otherwise. */
            'confirm_due_at' => $this->fulfilment_state === FulfilmentState::CompletionSubmitted ? $this->confirm_due_at?->toIso8601String() : null,
            /** The deadline passed with no answer: WHY ME staff are looking at it. */
            'buyer_response_overdue' => $this->attention === ChangeOrderState::BUYER_SILENT,
            'created_at' => $this->created_at?->toIso8601String(),
            'version' => $this->version,
            /** Status history, oldest first. Only on the single-order endpoints. */
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->filter(fn (OrderEvent $e) => in_array($e->domain, ['fulfilment', 'funds'], true))
                ->map(fn (OrderEvent $e) => [
                    'domain' => $e->domain,
                    'to' => $e->to_state,
                    /** @var 'buyer'|'seller'|'admin'|'system' */
                    'actor' => $e->actor_type,
                    // What the buyer or seller wrote (a decline reason, "sent with GIG"…). System reasons stay internal.
                    'note' => in_array($e->actor_type, ['buyer', 'seller'], true) ? $e->reason : null,
                    'at' => $e->created_at?->toIso8601String(),
                ])->values()->all()),
        ];
    }

    /**
     * What the seller is owed: what the buyer paid and keeps paid for (after refunds), less
     * WHY ME's commission on that part. Commission is never charged on refunded money.
     */
    private function sellerNet(int $refunded): int
    {
        $kept = max(0, $this->subtotal_kobo + $this->delivery_fee_kobo - $refunded);
        $commission = $this->commission_kobo <= 0 || $this->total_kobo <= 0
            ? 0
            : (int) min($this->commission_kobo, intdiv($this->commission_kobo * $kept + intdiv($this->total_kobo, 2), $this->total_kobo));

        return $kept - $commission;
    }

    /** A live or paid payout, or a seller's request that WHY ME declined (the seller sees why). */
    private function showPayout(?Payout $payout): bool
    {
        if ($payout === null) {
            return false;
        }

        return $payout->state !== PayoutState::Cancelled
            || ($payout->requested_at !== null && $payout->approved_at === null && $payout->failure_reason !== null);
    }
}
