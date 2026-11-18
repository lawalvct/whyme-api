<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Actions\SendReminders;
use Illuminate\Console\Command;

/** Hourly: confirm-delivery, Pro-ending and featured-ending reminders (NOT01, DEC07). Each is sent once. */
class SendRemindersCommand extends Command
{
    protected $signature = 'whyme:notifications-remind';

    protected $description = 'Remind buyers to confirm delivery and sellers that Pro or a featured listing is ending';

    public function handle(SendReminders $reminders): int
    {
        $this->info($reminders->handle().' reminder(s) sent.');

        return self::SUCCESS;
    }
}
