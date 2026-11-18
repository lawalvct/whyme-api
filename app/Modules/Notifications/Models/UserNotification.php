<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One notification for one person (NOT02). Written once per event key; the text is rendered
 * from `type` and `params` in the reader's language.
 *
 * @property string $id
 * @property string $user_id
 * @property string $event_key
 * @property NotificationType $type
 * @property string $category
 * @property array<string, string>|null $params
 * @property string|null $link
 * @property Carbon|null $read_at
 * @property Carbon|null $sms_sent_at
 * @property Carbon|null $created_at
 */
class UserNotification extends Model
{
    use HasUlids;
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'type' => NotificationType::class,
            'params' => 'array',
            'read_at' => 'datetime',
            'sms_sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Kept six months: the records they point to stay in their own history. */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMonths(6));
    }

    public function title(?string $locale = null): string
    {
        return __("notifications.{$this->type->value}.title", $this->params ?? [], $locale);
    }

    public function body(?string $locale = null): string
    {
        return __("notifications.{$this->type->value}.body", $this->params ?? [], $locale);
    }
}
