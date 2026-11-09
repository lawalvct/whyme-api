<?php

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Actions\CheckRefund;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use Illuminate\Console\Command;

/**
 * Re-checks payments that haven't reached a final answer (PAY07, docs/01 §8.4).
 * Scheduled every five minutes; also the safety net when a webhook never arrives,
 * which is always the case on a laptop (gateways can't reach localhost).
 */
class ReconcilePayments extends Command
{
    protected $signature = 'whyme:payments-reconcile {--limit=100 : Most payments to check in one run}';

    protected $description = 'Ask the gateways about open payments and refunds and apply their answers';

    public function handle(CheckCollection $check, CheckRefund $checkRefund): int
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

        // Open refunds, until the gateway gives a final answer (they can take days at the bank).
        $refunds = Refund::query()
            ->whereIn('state', [RefundState::Requested, RefundState::Processing, RefundState::NeedsAttention])
            ->whereNotNull('next_check_at')
            ->where('next_check_at', '<=', now())
            ->orderBy('next_check_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $refundTally = [];
        foreach ($refunds as $refund) {
            $state = $checkRefund->handle($refund, 'reconcile')->state->value;
            $refundTally[$state] = ($refundTally[$state] ?? 0) + 1;
        }
        if ($refunds->isNotEmpty()) {
            $this->info('Refunds checked '.$refunds->count().': '.collect($refundTally)->map(fn ($n, $s) => "$s $n")->implode(', '));
        }

        return self::SUCCESS;
    }
}
