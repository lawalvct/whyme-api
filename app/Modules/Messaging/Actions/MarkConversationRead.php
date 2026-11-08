<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Models\Conversation;

/**
 * Everything delivered so far counts as read for this side.
 */
class MarkConversationRead
{
    public function handle(User $reader, Conversation $conversation): void
    {
        Conversation::whereKey($conversation->getKey())->update([$conversation->readColumnFor($reader) => now()]);
    }
}
