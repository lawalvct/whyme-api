<?php

namespace App\Modules\Orders\Console;

use App\Modules\Orders\Actions\FlagSilentBuyers;
use Illuminate\Console\Command;

/** Hourly: orders whose buyer's confirmation deadline passed go to the staff queue (DEC07). */
class FlagSilentBuyersCommand extends Command
{
    protected $signature = 'whyme:orders-flag-silent';

    protected $description = 'Flag delivered orders whose buyer has not confirmed or reported a problem by the deadline';

    public function handle(FlagSilentBuyers $flag): int
    {
        $this->info($flag->handle().' order(s) flagged for staff.');

        return self::SUCCESS;
    }
}
