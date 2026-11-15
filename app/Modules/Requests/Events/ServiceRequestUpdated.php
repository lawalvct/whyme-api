<?php

namespace App\Modules\Requests\Events;

use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the customer's and provider's open screens that a service request changed.
 * Only the ID travels through Pusher; the apps fetch the rest. The provider hears
 * about a request only once it is visible to them (not held or rejected).
 */
class ServiceRequestUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly ServiceRequest $serviceRequest) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('users.'.$this->serviceRequest->customer_id)];
        if ($this->serviceRequest->status->isVisibleToProvider()) {
            $channels[] = new PrivateChannel('users.'.$this->serviceRequest->provider_id);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'request.updated';
    }

    /** @return array{request_id: string} */
    public function broadcastWith(): array
    {
        return ['request_id' => $this->serviceRequest->getKey()];
    }
}
