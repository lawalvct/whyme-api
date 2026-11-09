<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Jobs\SendPayout;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the gateway about a transfer by our reference and applies the answer: after a
 * webhook (which proves nothing on its own), from reconciliation, or when staff ask.
 */
class CheckPayout
{
    /** States the gateway can still change: sent or unclear, and paid ones that may be reversed. */
    private const CHECKABLE = [PayoutState::Processing, PayoutState::ReconciliationRequired, PayoutState::Succeeded];

    public function __construct(
        private readonly Gateways $gateways,
        private readonly SettlePayout $settle,
    ) {}

    /**
     * @param  'webhook'|'reconcile'|'staff'  $source
     */
    public function handle(Payout $payout, string $source): Payout
    {
        if (! in_array($payout->state, self::CHECKABLE, true)) {
            return $payout;
        }

        try {
            $result = $this->gateways->gateway($payout->gateway)->verifyTransfer($payout->getKey());
        } catch (GatewayUnavailable $e) {
            Log::warning('Payout check failed; will retry.', ['payout' => $payout->getKey(), 'error' => $e->getMessage()]);

            return DB::transaction(function () use ($payout) {
                $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
                $fresh->last_checked_at = now();
                $fresh->next_check_at = now()->addMinutes(10);
                $fresh->save();

                return $fresh;
            });
        }

        $settled = $this->settle->apply($payout, $result, $source);
        if ($settled->state === PayoutState::Queued) {
            SendPayout::dispatch($settled->getKey());
        }

        return $settled;
    }
}
