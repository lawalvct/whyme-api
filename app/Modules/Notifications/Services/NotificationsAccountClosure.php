<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\UserNotification;

/** The person's notifications and notification settings are deleted with the account. */
class NotificationsAccountClosure implements AccountClosure
{
    public function blockers(User $user): array
    {
        return [];
    }

    public function close(User $user): void
    {
        UserNotification::where('user_id', $user->getKey())->delete();
        NotificationPreference::where('user_id', $user->getKey())->delete();
    }
}
