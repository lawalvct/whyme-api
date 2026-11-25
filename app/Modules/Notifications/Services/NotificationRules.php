<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Disputes\Models\DisputeEvent;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\ApplicationEvent;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Notifications\Enums\NotificationType as T;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundEvent;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutEvent;
use App\Modules\Requests\Models\ServiceRequest;
use App\Modules\Requests\Models\ServiceRequestEvent;
use Illuminate\Support\Carbon;

/**
 * Who hears about what (NOT01). Each module already logs its own history (order events, request
 * events…); these rules read those rows after the transaction commits and notify the other side.
 * The history row's ID is the event key, so the same row never notifies twice.
 */
class NotificationRules
{
    public function __construct(private readonly Notifier $notifier) {}

    public function orderEvent(OrderEvent $event): void
    {
        $order = Order::find($event->order_id);
        if ($order === null) {
            return;
        }
        $key = fn (T $type) => "order_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $order->number, 'title' => $order->title];
        $link = "/orders/{$order->getKey()}";
        $to = [$event->domain, $event->to_state];

        if ($to === ['funds', 'held'] && $event->from_state === 'awaiting_collection') {
            // Verified payment (PAY04): the seller can start; the buyer has a receipt.
            $this->send($order->seller_id, T::OrderPaidSeller, $key, $params, $link);
            $this->send($order->buyer_id, T::OrderPaidBuyer, $key, $params + ['amount' => $this->naira($order->total_kobo)], $link);
        } elseif ($to === ['fulfilment', 'accepted']) {
            $this->send($order->buyer_id, T::OrderAccepted, $key, $params, $link);
        } elseif ($to === ['fulfilment', 'cancelled'] && $order->paid_at !== null && $event->actor_type === 'seller') {
            $this->send($order->buyer_id, T::OrderDeclined, $key, $params, $link);
        } elseif ($to === ['fulfilment', 'dispatched']) {
            $this->send($order->buyer_id, T::OrderDispatched, $key, $params, $link);
        } elseif ($to === ['fulfilment', 'completion_submitted']) {
            $this->send($order->buyer_id, T::OrderDelivered, $key, $params + ['date' => $this->date($order->confirm_due_at)], $link);
        } elseif ($to === ['fulfilment', 'completed'] && $event->actor_type === 'buyer') {
            $this->send($order->seller_id, T::OrderConfirmed, $key, $params, $link);
        } elseif ($to === ['fulfilment', 'completed'] && $event->actor_type === 'admin') {
            $this->send($order->seller_id, T::OrderReleaseQueued, $key, $params, $link);
        }
    }

    public function requestEvent(ServiceRequestEvent $event): void
    {
        $request = ServiceRequest::find($event->service_request_id);
        if ($request === null) {
            return;
        }
        $key = fn (T $type) => "request_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $request->number, 'title' => $request->title];
        $link = "/requests/{$request->getKey()}";
        $amount = isset($event->data['amount_kobo']) ? $this->naira((int) $event->data['amount_kobo']) : '';

        match ($event->to_state) {
            // A request that passed moderation (straight away, or after a moderator released it).
            'submitted' => $this->send($request->provider_id, T::RequestNew, $key, $params, $link),
            'rejected' => $this->send($request->customer_id, T::RequestRejected, $key, $params, $link),
            'accepted' => $event->from_state === 'submitted' ? $this->send($request->customer_id, T::RequestAccepted, $key, $params, $link) : null,
            'declined' => $this->send($request->customer_id, T::RequestDeclined, $key, $params, $link),
            'in_progress' => $this->send($request->customer_id, T::RequestStarted, $key, $params, $link),
            'cancelled' => $event->actor_type === 'customer' ? $this->send($request->provider_id, T::RequestCancelled, $key, $params, $link) : null,
            'quote_sent' => $this->send($request->customer_id, T::QuoteSent, $key, $params + ['amount' => $amount], $link),
            'quote_accepted' => $this->send($request->provider_id, T::QuoteAccepted, $key, $params + ['amount' => $amount], $link),
            'quote_declined' => $this->send($request->provider_id, T::QuoteDeclined, $key, $params + ['amount' => $amount], $link),
            default => null,
        };
    }

    public function applicationEvent(ApplicationEvent $event): void
    {
        $application = Application::find($event->application_id);
        if ($application === null) {
            return;
        }
        $vacancy = Vacancy::withTrashed()->find($application->vacancy_id);
        $key = fn (T $type) => "application_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $application->number, 'title' => $vacancy?->title ?? ''];
        $link = "/jobs/applications/{$application->getKey()}";

        match ($event->to_state) {
            'applied' => $this->send($application->employer_id, T::ApplicationNew, $key, $params, $link),
            'reviewing' => $this->send($application->applicant_id, T::ApplicationReviewing, $key, $params, $link),
            'shortlisted' => $this->send($application->applicant_id, T::ApplicationShortlisted, $key, $params, $link),
            'accepted' => $this->send($application->applicant_id, T::ApplicationAccepted, $key, $params, $link),
            'rejected' => $event->actor_type !== 'system' ? $this->send($application->applicant_id, T::ApplicationRejected, $key, $params, $link) : null,
            // A moderator stopped a held application: it never reached the employer.
            'refused' => $this->send($application->applicant_id, T::ApplicationRefused, $key, $params, $link),
            default => null,
        };
    }

    public function disputeEvent(DisputeEvent $event): void
    {
        $dispute = Dispute::find($event->dispute_id);
        $order = $dispute ? Order::find($dispute->order_id) : null;
        if ($dispute === null || $order === null) {
            return;
        }
        $key = fn (T $type) => "dispute_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $order->number, 'title' => $order->title];
        $link = "/orders/{$order->getKey()}";

        match ($event->to_state) {
            'open' => $event->from_state === null ? $this->send($order->seller_id, T::DisputeOpened, $key, $params, $link) : null,
            'evidence_requested' => $this->both($order, T::DisputeEvidence, $key, $params, $link),
            'resolved' => $this->both($order, T::DisputeDecided, $key, $params, $link),
            'closed' => $dispute->outcome?->value === 'withdrawn' ? $this->send($order->seller_id, T::DisputeWithdrawn, $key, $params, $link) : null,
            default => null,
        };
    }

    public function refundEvent(RefundEvent $event): void
    {
        $refund = Refund::find($event->refund_id);
        $order = $refund && $refund->payable_type === 'order' ? Order::find($refund->payable_id) : null;
        if ($order === null) {
            return;
        }
        $key = fn (T $type) => "refund_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $order->number, 'amount' => $this->naira(max(0, $refund->amount_kobo - (int) $refund->fee_kobo))];
        $link = "/orders/{$order->getKey()}";

        match ($event->to_state) {
            'succeeded' => $this->send($order->buyer_id, T::RefundSent, $key, $params, $link),
            'needs_attention' => $this->send($order->buyer_id, T::RefundNeedsDetails, $key, $params, $link),
            default => null,
        };
    }

    public function payoutEvent(PayoutEvent $event): void
    {
        $payout = Payout::find($event->payout_id);
        if ($payout === null) {
            return;
        }
        $order = Order::find($payout->order_id);
        $key = fn (T $type) => "payout_event:{$event->getKey()}:{$type->value}";
        $params = ['number' => $order?->number ?? '', 'amount' => $this->naira($payout->amount_kobo)];

        match ($event->to_state) {
            'succeeded' => $this->send($payout->seller_id, T::PayoutPaid, $key, $params, '/sell/payouts'),
            'failed', 'reversed' => $this->send($payout->seller_id, T::PayoutProblem, $key, $params, '/sell/payouts'),
            default => null,
        };
    }

    /** A moderator's decision on a listing (or a live listing taken down). */
    public function listingChanged(Listing $listing, ?string $from): void
    {
        $to = $listing->status->value;
        $key = fn (T $type) => "listing:{$listing->getKey()}:v{$listing->version}:{$type->value}";
        $params = ['title' => $listing->title, 'reason' => (string) ($listing->status_reason ?? '')];
        $link = "/sell/listings/{$listing->getKey()}";

        if ($from === 'pending_review' && $to === 'published') {
            $this->send($listing->seller_id, T::ListingApproved, $key, $params, $link);
        } elseif ($from === 'pending_review' && $to === 'rejected') {
            $this->send($listing->seller_id, T::ListingRejected, $key, $params, $link);
        } elseif ($from === 'published' && $to === 'hidden') {
            $this->send($listing->seller_id, T::ListingHidden, $key, $params, $link);
        }
    }

    public function vacancyChanged(Vacancy $vacancy, ?string $from): void
    {
        $to = $vacancy->status->value;
        $key = fn (T $type) => "vacancy:{$vacancy->getKey()}:v{$vacancy->version}:{$type->value}";
        $params = ['title' => $vacancy->title, 'reason' => (string) ($vacancy->status_reason ?? '')];
        $link = "/sell/jobs/{$vacancy->getKey()}";

        if ($from === 'pending_review' && $to === 'published') {
            $this->send($vacancy->employer_id, T::VacancyApproved, $key, $params, $link);
        } elseif ($from === 'pending_review' && $to === 'rejected') {
            $this->send($vacancy->employer_id, T::VacancyRejected, $key, $params, $link);
        }
    }

    public function purchasePaid(BillingPurchase $purchase): void
    {
        $this->send($purchase->user_id, T::PurchasePaid, fn (T $type) => "billing_purchase:{$purchase->getKey()}:{$type->value}", [
            'number' => $purchase->number,
            'item' => __("notifications.items.{$purchase->sku->value}"),
        ], '/sell/billing');
    }

    public function subscriptionEnded(Subscription $subscription): void
    {
        $this->send($subscription->user_id, T::PlanEnded, fn (T $type) => "subscription:{$subscription->getKey()}:{$type->value}", [
            'plan' => __("notifications.plans.{$subscription->plan}"),
        ], '/sell/billing');
    }

    /**
     * @param  callable(T): string  $key
     * @param  array<string, string>  $params
     */
    private function send(?string $userId, T $type, callable $key, array $params, ?string $link): void
    {
        $this->notifier->notify($userId, $type, $key($type), $params, $link);
    }

    /**
     * @param  callable(T): string  $key
     * @param  array<string, string>  $params
     */
    private function both(Order $order, T $type, callable $key, array $params, string $link): void
    {
        $this->send($order->buyer_id, $type, $key, $params, $link);
        $this->send($order->seller_id, $type, fn (T $t) => $key($t).':seller', $params, $link);
    }

    private function naira(int $kobo): string
    {
        return '₦'.number_format($kobo / 100, $kobo % 100 === 0 ? 0 : 2);
    }

    private function date(?Carbon $at): string
    {
        return $at ? $at->copy()->timezone('Africa/Lagos')->format('j M Y') : '';
    }
}
