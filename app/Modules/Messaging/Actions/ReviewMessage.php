<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Events\MessageDelivered;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * A moderator decides on a held message: deliver it, or refuse it with a
 * reason the sender sees. Deciding twice does nothing.
 */
class ReviewMessage
{
    public function approve(Message $message, Admin $moderator): Message
    {
        $changed = false;
        $message = DB::transaction(function () use ($message, $moderator, &$changed) {
            $fresh = Message::whereKey($message->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->status !== MessageStatus::Held) {
                return $fresh;
            }

            $fresh->forceFill([
                'status' => MessageStatus::Sent,
                'reviewed_by' => $moderator->getKey(),
                'reviewed_at' => now(),
                'delivered_at' => now(),
            ])->save();

            Conversation::whereKey($fresh->conversation_id)->update([
                'last_message_id' => $fresh->getKey(),
                'last_message_at' => $fresh->delivered_at,
            ]);
            $changed = true;

            return $fresh;
        });

        if ($changed) {
            $conversation = $message->conversation;
            $recipient = $conversation->buyer_id === $message->sender_id ? $conversation->seller_id : $conversation->buyer_id;
            MessageDelivered::dispatch($message, $recipient);
            Audit::record('message.approved', $message, actor: $moderator);
        }

        return $message;
    }

    public function reject(Message $message, Admin $moderator, string $reason): Message
    {
        $changed = false;
        $message = DB::transaction(function () use ($message, $moderator, $reason, &$changed) {
            $fresh = Message::whereKey($message->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->status !== MessageStatus::Held) {
                return $fresh;
            }

            $fresh->forceFill([
                'status' => MessageStatus::Rejected,
                'rejection_reason' => $reason,
                'reviewed_by' => $moderator->getKey(),
                'reviewed_at' => now(),
            ])->save();
            $changed = true;

            return $fresh;
        });

        if ($changed) {
            Audit::record('message.rejected', $message, new: ['reason' => $reason], actor: $moderator);
        }

        return $message;
    }
}
