<?php

namespace App\Modules\Monetisation\Console;

use App\Modules\Monetisation\Actions\ExpireEntitlements;
use Illuminate\Console\Command;

class ExpireEntitlementsCommand extends Command
{
    protected $signature = 'whyme:monetisation-expire';

    protected $description = 'Expires past-due Pro subscriptions and Featured placements and pauses excess listings above Basic caps (MON04, MON05).';

    public function handle(ExpireEntitlements $action): int
    {
        $summary = $action->handle();

        $this->info(sprintf(
            'Expired %d subscription(s), paused %d excess listing(s), expired %d featured placement(s).',
            $summary['expired_subscriptions'],
            $summary['paused_listings'],
            $summary['expired_placements'],
        ));

        return self::SUCCESS;
    }
}
