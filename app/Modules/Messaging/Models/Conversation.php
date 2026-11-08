<?php

namespace App\Modules\Messaging\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A chat between someone interested in a listing or business/provider page (the
 * buyer) and its owner (the seller). One per person per thing.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $buyer_id
 * @property string $seller_id
 * @property string|null $last_message_id
 * @property Carbon|null $last_message_at
 * @property Carbon|null $buyer_read_at
 * @property Carbon|null $seller_read_at
 * @property Carbon|null $closed_at
 * @property string|null $closed_reason
 * @property int|null $closed_by
 * @property-read Model|null $subject
 * @property-read User $buyer
 * @property-read User $seller
 * @property-read Message|null $lastMessage
 */
#[Fillable(['subject_type', 'subject_id', 'buyer_id', 'seller_id'])]
class Conversation extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'buyer_read_at' => 'datetime',
            'seller_read_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return BelongsTo<Message, $this> */
    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'last_message_id');
    }

    /**
     * Conversations the user is part of.
     *
     * @param  Builder<Conversation>  $query
     */
    public function scopeFor(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q->where('buyer_id', $user->getKey())->orWhere('seller_id', $user->getKey()));
    }

    /** Closed by WHY ME staff: both sides can still read it, nobody can send. */
    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function isParticipant(User $user): bool
    {
        return $this->buyer_id === $user->getKey() || $this->seller_id === $user->getKey();
    }

    /** @return 'buyer'|'seller' */
    public function roleOf(User $user): string
    {
        return $this->buyer_id === $user->getKey() ? 'buyer' : 'seller';
    }

    public function otherPartyId(User $user): string
    {
        return $this->roleOf($user) === 'buyer' ? $this->seller_id : $this->buyer_id;
    }

    public function readColumnFor(User $user): string
    {
        return $this->roleOf($user).'_read_at';
    }
}
