<?php

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Console\Command;

/**
 * Re-checks payments that haven't reached a final answer (PAY07, docs/01 §8.4).
 * Scheduled every five minutes; also the safety net when a webhook never arrives,
 * which is always the case on a laptop (gateways can't reach localhost).
 */
class ReconcilePayments extends Command
{
    protected $signature = 'whyme:payments-reconcile {--limit=100 : Most payments to check in one run}';

    protected $description = 'Ask the gateways about open payments and apply their answers';

    public function handle(CheckCollection $check): int
    {
        $due = PaymentIntent::query()
            ->whereIn('state', [PaymentState::AwaitingPayment, PaymentState::PendingVerification, PaymentState::Unknown])
            ->whereNotNull('next_check_at')
            ->where('next_check_at', '<=', now())
            ->orderBy('next_check_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $tally = [];
        foreach ($due as $intent) {
            $state = $check->handle($intent, 'reconcile')->state->value;
            $tally[$state] = ($tally[$state] ?? 0) + 1;
        }

        $this->info($due->isEmpty()
            ? 'No payments due for a check.'
            : 'Checked '.$due->count().': '.collect($tally)->map(fn ($n, $s) => "$s $n")->implode(', '));

        return self::SUCCESS;
    }
}
