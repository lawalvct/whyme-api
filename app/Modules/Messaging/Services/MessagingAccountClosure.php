<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Chats when an account is deleted: they are closed so nobody can write to the deleted person.
 * The messages stay for the other person and for dispute evidence; the deleted person's name
 * shows as "Deleted account" because the user record itself is anonymised.
 */
class MessagingAccountClosure implements AccountClosure
{
    public function blockers(User $user): array
    {
        return [];
    }

    public function close(User $user): void
    {
        Conversation::where(fn (Builder $q) => $q->where('buyer_id', $user->getKey())->orWhere('seller_id', $user->getKey()))
            ->whereNull('closed_at')
            ->update(['closed_at' => now(), 'closed_reason' => 'account_deleted']);
    }
}
