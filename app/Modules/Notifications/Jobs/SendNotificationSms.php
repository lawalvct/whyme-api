<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Identity\Services\Sms\SmsDeliveryFailed;
use App\Modules\Identity\Services\Sms\SmsGateway;
use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Texts an essential notice to the person, in their saved language (docs/01 §9). Sent at most
 * once per notification: the row is marked before sending, so a retried job never texts twice.
 * The text carries only an order number or a short generic line, never names or amounts owed.
 */
class SendNotificationSms implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $notificationId)
    {
        $this->onQueue('notifications');
    }

    public function handle(SmsGateway $sms): void
    {
        $notification = DB::transaction(function () {
            $found = UserNotification::with('user')->lockForUpdate()->find($this->notificationId);
            if ($found === null || $found->sms_sent_at !== null || $found->user?->phone === null) {
                return null;
            }
            $found->forceFill(['sms_sent_at' => now()])->save();

            return $found;
        });
        if ($notification === null) {
            return;
        }

        $user = $notification->user;
        try {
            $sms->send($user->phone, __("notifications.{$notification->type->value}.sms", $notification->params ?? [], $user->locale));
        } catch (SmsDeliveryFailed $e) {
            // Best effort: the inbox already has it. Reported for the team, never retried into duplicates.
            report($e);
        }
    }
}
