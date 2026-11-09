<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\ChangeOrderState;
use App\Modules\Orders\Actions\PayForOrder;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Http\Requests\DeclineOrderRequest;
use App\Modules\Orders\Http\Requests\OrderActionRequest;
use App\Modules\Orders\Http\Requests\OrderQuoteRequest;
use App\Modules\Orders\Http\Requests\PayOrderRequest;
use App\Modules\Orders\Http\Requests\PlaceOrderRequest;
use App\Modules\Orders\Http\Resources\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Checkout;
use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Protected orders (JRN01, docs/01 §8.4). Someone else's order is a 404, never a 403.
 * A browser coming back from the gateway never marks anything paid: only the server's
 * own check with the gateway (or a signed webhook) does (PAY04).
 */
class OrderController
{
    /**
     * The checkout summary: amounts worked out by the server for this product, quantity and
     * pickup/delivery choice, plus the buyer terms to acknowledge. Nothing is saved.
     */
    public function quote(OrderQuoteRequest $request, Checkout $checkout): JsonResponse
    {
        $terms = $checkout->terms();
        $listing = $checkout->listing($request->user(), $request->validated('listing_id'));
        $quote = $checkout->quote($listing, (int) $request->validated('quantity'), $request->validated('fulfilment_method'));

        return response()->json(['data' => $quote + [
            'terms' => ['id' => $terms->id, 'version' => $terms->version, 'title' => $terms->title],
        ]]);
    }

    /**
     * Places the order (awaiting payment). Send an `Idempotency-Key`; a retry returns the same order.
     */
    public function store(PlaceOrderRequest $request, PlaceOrder $action): JsonResponse
    {
        /** @var array{listing_id: string, quantity: int, fulfilment_method: 'pickup'|'delivery', delivery?: array{location_id?: int|null, address?: string|null, note?: string|null}|null, client_id?: string|null} $input */
        $input = $request->validated();
        $order = $action->handle($request->user(), $input);

        return OrderResource::make($this->load($order))->response()->setStatusCode(201);
    }

    /**
     * My orders, newest first: `role=buying` (default) or `role=selling` (paid orders only).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['role' => ['nullable', Rule::in(['buying', 'selling'])]]);
        /** @var User $user */
        $user = $request->user();
        $selling = $request->query('role') === 'selling';

        $orders = Order::query()
            ->when($selling,
                fn ($q) => $q->where('seller_id', $user->getKey())->whereNotNull('paid_at'),
                fn ($q) => $q->where('buyer_id', $user->getKey()))
            ->with(['buyer', 'seller', 'deliveryLocation', 'latestPayment', 'latestDispute', 'refunds', 'latestPayout'])
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, string $order): OrderResource
    {
        return OrderResource::make($this->load($this->find($request->user(), $order)));
    }

    /**
     * Opens the gateway's checkout page for an unpaid order. `checkout_url` is where to send
     * the buyer; it is null when there is nothing to pay right now (already paid, or a bank
     * transfer is still being confirmed), and `order` then says where things stand.
     */
    public function pay(PayOrderRequest $request, string $order, PayForOrder $action): JsonResponse
    {
        $found = $this->find($request->user(), $order);
        $intent = $action->handle($request->user(), $found, $request->validated('gateway') ?? 'paystack');

        return response()->json(['data' => [
            'checkout_url' => $intent->state === PaymentState::AwaitingPayment ? $intent->checkout_url : null,
            'reference' => $intent->id,
            'order' => OrderResource::make($this->load($found->fresh())),
        ]]);
    }

    /**
     * Asks the gateway about this order's latest payment now, e.g. when the buyer comes back
     * from the payment page, and returns the order as it stands afterwards.
     */
    public function checkPayment(Request $request, string $order, CheckCollection $check): OrderResource
    {
        $found = $this->find($request->user(), $order);

        if ($found->buyer_id === $request->user()->getKey()) {
            $intent = PaymentIntent::forPayable('order', $found->getKey())->latest('id')->first();
            if ($intent !== null && $intent->state->isOpen()) {
                $check->handle($intent, 'return');
            }
        }

        return OrderResource::make($this->load($found->fresh()));
    }

    /**
     * How many orders wait for this person: to accept or send (`selling`), or to confirm (`buying`).
     * For the badge on the Orders link.
     */
    public function counts(Request $request): JsonResponse
    {
        $id = $request->user()->getKey();

        return response()->json(['data' => [
            'selling' => Order::where('seller_id', $id)->whereNotNull('paid_at')
                ->whereIn('fulfilment_state', [FulfilmentState::Paid, FulfilmentState::Accepted])->count(),
            'buying' => Order::where('buyer_id', $id)
                ->whereIn('fulfilment_state', [FulfilmentState::Dispatched, FulfilmentState::CompletionSubmitted])->count(),
        ]]);
    }

    /**
     * Seller: accept a paid order. Send the `version` you were looking at.
     */
    public function accept(OrderActionRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'accept', $action);
    }

    /**
     * Seller: decline a paid order, with a reason the buyer sees. The money stays held until WHY ME refunds the buyer.
     */
    public function decline(DeclineOrderRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'decline', $action);
    }

    /**
     * Seller: sent (delivery) or ready for pickup. An optional note goes in the history.
     */
    public function dispatch(OrderActionRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'dispatch', $action);
    }

    /**
     * Seller: delivered or handed over. Asks the buyer to confirm.
     */
    public function complete(OrderActionRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'complete', $action);
    }

    /**
     * Buyer: "I got it". Makes the money eligible for WHY ME to release to the seller.
     * Confirming again does nothing.
     */
    public function confirm(OrderActionRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'confirm', $action);
    }

    /**
     * Buyer: cancel an order that isn't paid yet.
     */
    public function cancel(OrderActionRequest $request, string $order, ChangeOrderState $action): OrderResource
    {
        return $this->act($request, $order, 'cancel', $action);
    }

    /**
     * @param  'accept'|'decline'|'dispatch'|'complete'|'confirm'|'cancel'  $name
     */
    private function act(OrderActionRequest $request, string $order, string $name, ChangeOrderState $action): OrderResource
    {
        $found = $this->find($request->user(), $order);
        $changed = $action->handle($request->user(), $found, $name, (int) $request->validated('version'), $request->validated('note'));

        return OrderResource::make($this->load($changed));
    }

    private function find(User $user, string $id): Order
    {
        return Order::for($user)->findOrFail($id);
    }

    private function load(Order $order): Order
    {
        return $order->load(['buyer', 'seller', 'deliveryLocation', 'latestPayment', 'latestDispute', 'refunds', 'latestPayout', 'events']);
    }
}
