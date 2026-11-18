<?php

namespace App\Modules\Notifications\Events;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the person's open screens that something new arrived, so the bell updates at once.
 * Carries only the ID and type: the screen fetches the text (SAF06, no content in the signal).
 */
class NotificationCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly UserNotification $notification) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->notification->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return ['id' => $this->notification->getKey(), 'type' => $this->notification->type->value];
    }
}
