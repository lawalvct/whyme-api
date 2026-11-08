<?php

namespace App\Modules\Messaging\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Services\ConversationPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A conversation in the signed-in user's inbox: what it's about, who is on
 * the other side (never their phone number), the latest message they may see,
 * and how many are unread.
 *
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $presenter = new ConversationPresenter;
        $last = $this->lastMessage;

        return [
            'id' => $this->id,
            'role' => $this->roleOf($viewer),
            // Typed by hand in @whyme/data (Conversation): the spec generator infers it loosely.
            'subject' => $presenter->subject($this->resource),
            'other_party' => ['name' => $presenter->otherPartyName($this->resource, $viewer)],
            // Closed by WHY ME: both sides can read it, nobody can send. The reason is shown to both.
            'closed' => $this->isClosed(),
            'closed_reason' => $this->closed_reason,
            'last_message' => $last === null ? null : [
                'body' => $last->status === MessageStatus::Removed ? null : mb_strimwidth($last->body, 0, 120, '…'),
                'mine' => $last->sender_id === $viewer->getKey(),
                'at' => $last->delivered_at?->toIso8601String(),
            ],
            'unread_count' => (int) ($this->unread_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
