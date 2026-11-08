<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\PayForOrder;
use App\Modules\Orders\Actions\PlaceOrder;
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
            ->with(['buyer', 'seller', 'deliveryLocation', 'latestPayment'])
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

    private function find(User $user, string $id): Order
    {
        return Order::for($user)->findOrFail($id);
    }

    private function load(Order $order): Order
    {
        return $order->load(['buyer', 'seller', 'deliveryLocation', 'latestPayment', 'events']);
    }
}
