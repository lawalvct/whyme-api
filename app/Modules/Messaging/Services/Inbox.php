<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reading a user's conversations: what they may see, newest first, and how
 * many delivered messages from the other side they haven't read yet.
 */
class Inbox
{
    /**
     * Conversations with something to show: a delivered message, or one the user
     * sent that is still held for review.
     *
     * @return Builder<Conversation>
     */
    public function query(User $user): Builder
    {
        return Conversation::for($user)
            ->where(fn (Builder $q) => $q->whereNotNull('last_message_at')
                ->orWhereHas('messages', fn (Builder $m) => $m->where('sender_id', $user->getKey())))
            ->with(ConversationPresenter::with())
            ->withCount(['messages as unread_count' => fn (Builder $m) => $this->unreadConstraint($m, $user)])
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->orderByDesc('id');
    }

    public function find(User $user, string $id): Conversation
    {
        return Conversation::for($user)
            ->with(ConversationPresenter::with())
            ->withCount(['messages as unread_count' => fn (Builder $m) => $this->unreadConstraint($m, $user)])
            ->findOrFail($id);
    }

    /** Unread messages across all conversations, for the badge in the header. */
    public function unreadCount(User $user): int
    {
        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where(fn (Builder $q) => $q->where('conversations.buyer_id', $user->getKey())->orWhere('conversations.seller_id', $user->getKey()))
            ->where(fn (Builder $m) => $this->unreadConstraint($m, $user))
            ->count();
    }

    /**
     * A page of messages the user may see, newest first, before a message ID (ULIDs sort by time).
     *
     * @return Collection<int, Message>
     */
    public function messages(User $user, Conversation $conversation, ?string $before, int $limit = 30): Collection
    {
        return $conversation->messages()
            ->where(fn (Builder $q) => $q->whereIn('status', [MessageStatus::Sent, MessageStatus::Removed])->orWhere('sender_id', $user->getKey()))
            ->when($before, fn (Builder $q, string $id) => $q->where('id', '<', $id))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Delivered, from the other side, and newer than this side last read.
     *
     * @param  Builder<Message>  $messages
     */
    private function unreadConstraint(Builder $messages, User $user): void
    {
        $id = $user->getKey();
        $messages->where('messages.status', MessageStatus::Sent)
            ->where('messages.sender_id', '!=', $id)
            ->where(function (Builder $q) use ($id) {
                $q->where(fn (Builder $b) => $b->where('conversations.buyer_id', $id)
                    ->where(fn (Builder $r) => $r->whereNull('conversations.buyer_read_at')
                        ->orWhereColumn('messages.delivered_at', '>', 'conversations.buyer_read_at')))
                    ->orWhere(fn (Builder $s) => $s->where('conversations.seller_id', $id)
                        ->where(fn (Builder $r) => $r->whereNull('conversations.seller_read_at')
                            ->orWhereColumn('messages.delivered_at', '>', 'conversations.seller_read_at')));
            });
    }
}
