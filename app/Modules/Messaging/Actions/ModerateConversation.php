<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Events\ConversationUpdated;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Platform\Services\Audit;

/**
 * What staff with `chats.review` can do in a conversation when needed (a
 * report, a dispute, abuse): read it (logged with a reason), take a delivered
 * message down, or close the conversation so nobody can send. Every step is
 * audited and both sides' open screens update.
 */
class ModerateConversation
{
    /** Reading someone's private chat is logged every time, with why. */
    public function recordAccess(Conversation $conversation, Admin $staff, string $reason): void
    {
        Audit::record('conversation.accessed', $conversation, new: ['reason' => $reason], actor: $staff);
    }

    public function removeMessage(Message $message, Admin $staff, string $reason): Message
    {
        if ($message->status === MessageStatus::Removed) {
            return $message;
        }

        $old = $message->status->value;
        $message->forceFill([
            'status' => MessageStatus::Removed,
            'removed_at' => now(),
            'removed_by' => $staff->getKey(),
            'removed_reason' => $reason,
        ])->save();

        Audit::record('message.removed', $message, old: ['status' => $old], new: ['reason' => $reason], actor: $staff);
        ConversationUpdated::dispatch($message->conversation);

        return $message;
    }

    public function close(Conversation $conversation, Admin $staff, string $reason): Conversation
    {
        if ($conversation->isClosed()) {
            return $conversation;
        }

        $conversation->forceFill(['closed_at' => now(), 'closed_reason' => $reason, 'closed_by' => $staff->getKey()])->save();
        Audit::record('conversation.closed', $conversation, new: ['reason' => $reason], actor: $staff);
        ConversationUpdated::dispatch($conversation);

        return $conversation;
    }

    public function reopen(Conversation $conversation, Admin $staff): Conversation
    {
        if (! $conversation->isClosed()) {
            return $conversation;
        }

        $old = ['closed_reason' => $conversation->closed_reason];
        $conversation->forceFill(['closed_at' => null, 'closed_reason' => null, 'closed_by' => null])->save();
        Audit::record('conversation.reopened', $conversation, old: $old, actor: $staff);
        ConversationUpdated::dispatch($conversation);

        return $conversation;
    }
}
