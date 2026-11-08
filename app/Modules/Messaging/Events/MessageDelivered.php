<?php

namespace App\Modules\Messaging\Events;

use App\Modules\Messaging\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the recipient's open inbox or conversation that a message arrived
 * (Pusher private channel `users.{id}`). Only IDs are sent: the app fetches
 * the message itself, so nothing private sits in Pusher. Live updates are a
 * nicety; the apps also check for new messages on their own (NOT01).
 */
class MessageDelivered implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Message $message,
        public readonly string $recipientId,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->recipientId)];
    }

    public function broadcastAs(): string
    {
        return 'message.delivered';
    }

    /** @return array{conversation_id: string, message_id: string} */
    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->message->conversation_id, 'message_id' => $this->message->getKey()];
    }
}
