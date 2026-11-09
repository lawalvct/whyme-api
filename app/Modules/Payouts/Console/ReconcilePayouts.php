<?php

namespace App\Modules\Payouts\Console;

use App\Modules\Payouts\Actions\CheckPayout;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Console\Command;

/**
 * Re-checks payouts the gateway hasn't given a final answer on (FIN05, PAY07). Scheduled
 * every five minutes; the safety net for webhooks that never arrive (always the case locally).
 */
class ReconcilePayouts extends Command
{
    protected $signature = 'whyme:payouts-reconcile {--limit=100 : Most payouts to check in one run}';

    protected $description = 'Ask the gateways about payouts in progress and apply their answers';

    public function handle(CheckPayout $check): int
    {
        $due = Payout::query()
            ->whereIn('state', [PayoutState::Processing, PayoutState::ReconciliationRequired])
            ->whereNotNull('next_check_at')
            ->where('next_check_at', '<=', now())
            ->orderBy('next_check_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $tally = [];
        foreach ($due as $payout) {
            $state = $check->handle($payout, 'reconcile')->state->value;
            $tally[$state] = ($tally[$state] ?? 0) + 1;
        }

        $this->info($due->isEmpty()
            ? 'No payouts due for a check.'
            : 'Checked '.$due->count().': '.collect($tally)->map(fn ($n, $s) => "$s $n")->implode(', '));

        return self::SUCCESS;
    }
}
