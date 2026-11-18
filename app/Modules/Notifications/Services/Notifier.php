<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Jobs\SendNotificationSms;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Platform\Services\Settings;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Writes one notification for one person (NOT01, NOT02, AT52). The event key is unique per
 * person, so a replayed action (a retried webhook, a resent request) never notifies twice. The
 * inbox row is the record; the live signal and the text message are best-effort copies.
 */
class Notifier
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * @param  array<string, string|int>  $params  approved, non-sensitive values only (SAF06)
     */
    public function notify(?string $userId, NotificationType $type, string $eventKey, array $params = [], ?string $link = null): ?UserNotification
    {
        if ($userId === null) {
            return null;
        }
        $preferences = NotificationPreference::for($userId);
        if (! $preferences->allows($type->category())) {
            return null;
        }

        $notification = new UserNotification;
        $notification->forceFill([
            'user_id' => $userId,
            'event_key' => mb_substr($eventKey, 0, 160),
            'type' => $type,
            'category' => $type->category(),
            'params' => array_map(fn ($v) => (string) $v, $params) ?: null,
            'link' => $link,
            'created_at' => now(),
        ]);

        try {
            $notification->save();
        } catch (UniqueConstraintViolationException) {
            return null; // already told about this event
        }

        NotificationCreated::dispatch($notification);

        if ($type->sendsSms() && $preferences->sms && (bool) $this->settings->get('notifications.sms_enabled', false)) {
            SendNotificationSms::dispatch($notification->getKey())->afterCommit();
        }

        return $notification;
    }
}
