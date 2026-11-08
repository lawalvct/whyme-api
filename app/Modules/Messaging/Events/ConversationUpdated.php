<?php

namespace App\Modules\Messaging\Events;

use App\Modules\Messaging\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Staff changed a conversation (closed or reopened it, removed a message):
 * both sides' open screens reload it. Only the ID is sent.
 */
class ConversationUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly Conversation $conversation) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.'.$this->conversation->buyer_id),
            new PrivateChannel('users.'.$this->conversation->seller_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    /** @return array{conversation_id: string} */
    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversation->getKey()];
    }
}
