<?php

namespace App\Modules\Requests\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\PayForOrder;
use App\Modules\Orders\Actions\PlaceServiceOrder;
use App\Modules\Orders\Http\Requests\PayOrderRequest;
use App\Modules\Orders\Http\Resources\OrderResource;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Requests\Actions\AcceptServiceQuote;
use App\Modules\Requests\Actions\ChangeServiceRequestState;
use App\Modules\Requests\Actions\CreateServiceRequest;
use App\Modules\Requests\Actions\DeclineServiceQuote;
use App\Modules\Requests\Actions\SendServiceQuote;
use App\Modules\Requests\Enums\QuoteStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Http\Requests\DeclineServiceRequestRequest;
use App\Modules\Requests\Http\Requests\SendServiceQuoteRequest;
use App\Modules\Requests\Http\Requests\ServiceRequestActionRequest;
use App\Modules\Requests\Http\Requests\StoreServiceRequestRequest;
use App\Modules\Requests\Http\Resources\ServiceRequestResource;
use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Customer service requests (REQ01–REQ03, JRN02). Someone else's request is a
 * 404, never a 403.
 */
class ServiceRequestController
{
    /**
     * My service requests, newest first: `role=customer` (default) or `role=provider`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'role' => ['nullable', Rule::in(['customer', 'provider'])],
            'status' => ['nullable', Rule::enum(RequestStatus::class)],
        ]);
        /** @var User $user */
        $user = $request->user();
        $asProvider = ($filters['role'] ?? 'customer') === 'provider';

        $requests = ServiceRequest::query()
            ->when(
                $asProvider,
                fn ($q) => $q->where('provider_id', $user->getKey())
                    ->whereNotIn('status', [RequestStatus::Held, RequestStatus::Rejected]),
                fn ($q) => $q->where('customer_id', $user->getKey()),
            )
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(ServiceRequestResource::WITH)
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return ServiceRequestResource::collection($requests);
    }

    /**
     * How many requests wait for this person: for the provider to answer (`provider`),
     * or for the customer to confirm completion (`customer`).
     */
    public function counts(Request $request): JsonResponse
    {
        $id = $request->user()->getKey();

        return response()->json(['data' => [
            'provider' => ServiceRequest::where('provider_id', $id)
                ->where(function ($q) {
                    $q->whereIn('status', [RequestStatus::Submitted, RequestStatus::InProgress])
                        ->orWhere(function ($accepted) {
                            $accepted->where('status', RequestStatus::Accepted)
                                ->where(function ($ready) {
                                    $ready->whereNotNull('accepted_quote_id')
                                        ->orWhereDoesntHave('quotes', fn ($quotes) => $quotes->where('status', QuoteStatus::Sent));
                                });
                        });
                })
                ->count(),
            'customer' => ServiceRequest::where('customer_id', $id)
                ->where(function ($q) {
                    $q->where('status', RequestStatus::CompletionSubmitted)
                        ->orWhere(function ($quoted) {
                            $quoted->whereIn('status', [RequestStatus::Submitted, RequestStatus::Accepted])
                                ->whereNull('accepted_quote_id')
                                ->whereHas('quotes', fn ($quotes) => $quotes->where('status', QuoteStatus::Sent));
                        });
                })
                ->count(),
        ]]);
    }

    /**
     * Sends a service request to a provider. Send an `Idempotency-Key` and `client_id`;
     * a replay returns the same request.
     */
    public function store(StoreServiceRequestRequest $request, CreateServiceRequest $action): ServiceRequestResource
    {
        $serviceRequest = $action->handle($request->user(), $request->validated());

        return ServiceRequestResource::make($this->load($serviceRequest));
    }

    public function show(Request $request, string $serviceRequest): ServiceRequestResource
    {
        return ServiceRequestResource::make($this->load($this->find($request->user(), $serviceRequest)));
    }

    /**
     * Provider: accept a submitted service request.
     */
    public function accept(ServiceRequestActionRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'accept', $action);
    }

    /**
     * Provider: decline a service request, with a reason the customer sees.
     */
    public function decline(DeclineServiceRequestRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'decline', $action);
    }

    /**
     * Provider: mark work started (`in_progress`).
     */
    public function start(ServiceRequestActionRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'start', $action);
    }

    /**
     * Provider: mark work finished (`completion_submitted`), asking the customer to confirm.
     */
    public function complete(ServiceRequestActionRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'complete', $action);
    }

    /**
     * Customer: confirm the service is completed. Repeating is a no-op (STA01).
     */
    public function confirm(ServiceRequestActionRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'confirm', $action);
    }

    /**
     * Customer: cancel a request before work has started.
     */
    public function cancel(ServiceRequestActionRequest $request, string $serviceRequest, ChangeServiceRequestState $action): ServiceRequestResource
    {
        return $this->act($request, $serviceRequest, 'cancel', $action);
    }

    /**
     * Provider: send or revise a price quote (`v1`, `v2`…) for this request (ORD05).
     */
    public function sendQuote(SendServiceQuoteRequest $request, string $serviceRequest, SendServiceQuote $action): ServiceRequestResource
    {
        $found = $this->find($request->user(), $serviceRequest);
        /** @var array{version: int, amount_kobo: int, scope: string, estimated_days?: int|null} $input */
        $input = $request->validated();
        $changed = $action->handle($request->user(), $found, $input);

        return ServiceRequestResource::make($this->load($changed));
    }

    /**
     * Customer: accept a specific quote version, locking in the agreed price (ORD05).
     */
    public function acceptQuote(ServiceRequestActionRequest $request, string $serviceRequest, string $quote, AcceptServiceQuote $action): ServiceRequestResource
    {
        $found = $this->find($request->user(), $serviceRequest);
        $changed = $action->handle(
            $request->user(),
            $found,
            $quote,
            (int) $request->validated('version'),
        );

        return ServiceRequestResource::make($this->load($changed));
    }

    /**
     * Customer: decline a specific quote version (e.g. asking for a revised price).
     */
    public function declineQuote(ServiceRequestActionRequest $request, string $serviceRequest, string $quote, DeclineServiceQuote $action): ServiceRequestResource
    {
        $found = $this->find($request->user(), $serviceRequest);
        $changed = $action->handle(
            $request->user(),
            $found,
            $quote,
            (int) $request->validated('version'),
            $request->validated('note'),
        );

        return ServiceRequestResource::make($this->load($changed));
    }

    /**
     * Customer: open protected checkout for the agreed quote amount on this service request (ORD05, JRN02).
     * Creates or reuses the linked protected order (`kind = service`) and returns Paystack's `checkout_url`.
     */
    public function pay(
        PayOrderRequest $request,
        string $serviceRequest,
        PlaceServiceOrder $placeServiceOrder,
        PayForOrder $payForOrder,
    ): JsonResponse {
        $found = $this->find($request->user(), $serviceRequest);
        $order = $placeServiceOrder->handle($request->user(), $found);
        $intent = $payForOrder->handle($request->user(), $order, $request->validated('gateway') ?? 'paystack');

        $freshOrder = $order->fresh()->load(['buyer', 'seller', 'deliveryLocation', 'latestPayment', 'latestDispute', 'refunds', 'latestPayout']);

        return response()->json(['data' => [
            'checkout_url' => $intent->state === PaymentState::AwaitingPayment ? $intent->checkout_url : null,
            'reference' => $intent->id,
            'order_id' => $freshOrder->id,
            'order' => OrderResource::make($freshOrder),
            'request' => ServiceRequestResource::make($this->load($found->fresh())),
        ]]);
    }

    /**
     * @param  'accept'|'decline'|'start'|'complete'|'confirm'|'cancel'  $name
     */
    private function act(ServiceRequestActionRequest $request, string $serviceRequest, string $name, ChangeServiceRequestState $action): ServiceRequestResource
    {
        $found = $this->find($request->user(), $serviceRequest);
        $changed = $action->handle(
            $request->user(),
            $found,
            $name,
            (int) $request->validated('version'),
            $request->validated('note'),
        );

        return ServiceRequestResource::make($this->load($changed));
    }

    private function find(User $user, string $id): ServiceRequest
    {
        return ServiceRequest::for($user)->findOrFail($id);
    }

    private function load(ServiceRequest $serviceRequest): ServiceRequest
    {
        return $serviceRequest->load([...ServiceRequestResource::WITH, 'events']);
    }
}
