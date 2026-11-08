<?php

namespace App\Modules\Messaging\Models;

use App\Modules\Identity\Models\Admin;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $conversation_id
 * @property string $sender_id
 * @property string|null $client_id
 * @property string $body
 * @property MessageStatus $status
 * @property list<string>|null $moderation_reasons
 * @property string|null $rejection_reason
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $removed_at
 * @property string|null $removed_reason
 * @property int|null $removed_by
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read User $sender
 * @property-read Admin|null $reviewer
 */
#[Fillable(['conversation_id', 'sender_id', 'client_id', 'body', 'status', 'moderation_reasons', 'delivered_at'])]
class Message extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'status' => MessageStatus::class,
            'moderation_reasons' => 'array',
            'reviewed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    /**
     * Whether this user may see the message: the other side sees delivered ones
     * (and the note that one was removed), never held or refused ones.
     */
    public function isVisibleTo(User $user): bool
    {
        return in_array($this->status, [MessageStatus::Sent, MessageStatus::Removed], true)
            || $this->sender_id === $user->getKey();
    }
}
