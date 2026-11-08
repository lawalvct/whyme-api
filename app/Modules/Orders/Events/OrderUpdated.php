<?php

namespace App\Modules\Orders\Events;

use App\Modules\Orders\Models\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the buyer's and seller's open screens that an order changed (paid, and later
 * accepted, sent, confirmed…). Only the ID travels through Pusher; the apps fetch the rest.
 * The seller hears about an order only once it is paid.
 */
class OrderUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly Order $order) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('users.'.$this->order->buyer_id)];
        if ($this->order->paid_at !== null) {
            $channels[] = new PrivateChannel('users.'.$this->order->seller_id);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.updated';
    }

    /** @return array{order_id: string} */
    public function broadcastWith(): array
    {
        return ['order_id' => $this->order->getKey()];
    }
}
