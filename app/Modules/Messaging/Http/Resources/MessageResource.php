<?php

namespace App\Modules\Messaging\Http\Resources;

use App\Modules\Messaging\Enums\MessageStatus;
use App\Modules\Messaging\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One message as the signed-in user sees it. `held` and `rejected` only ever
 * reach their sender, with the moderator's reason when it was refused.
 *
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mine = $this->sender_id === $request->user()?->getKey();
        $removed = $this->status === MessageStatus::Removed;

        return [
            'id' => $this->id,
            'client_id' => $mine ? $this->client_id : null,
            'conversation_id' => $this->conversation_id,
            // Taken down by staff: neither side gets the text back, only that it was removed.
            'body' => $removed ? null : $this->body,
            'mine' => $mine,
            'status' => $this->status->value,
            'rejection_reason' => $mine && $this->status === MessageStatus::Rejected ? $this->rejection_reason : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
