<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Actions\ApplyPayoutToOrder;
use App\Modules\Payments\Data\TransferResult;
use App\Modules\Payments\Enums\TransferStatus;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Support\Facades\DB;

/**
 * Applies the gateway's answer about a transfer (from sending it, a webhook, or a check).
 * Success is the only answer that pays the seller; a reversal after success restores what is
 * owed, once (FIN05, FIN06). Ledger postings are keyed so a replay never posts twice.
 */
class SettlePayout
{
    public function __construct(
        private readonly PostTransaction $ledger,
        private readonly ApplyPayoutToOrder $orders,
    ) {}

    /**
     * @param  'worker'|'webhook'|'reconcile'|'staff'  $source
     */
    public function apply(Payout $payout, TransferResult $result, string $source): Payout
    {
        return DB::transaction(function () use ($payout, $result, $source) {
            $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            $fresh->last_checked_at = now();
            $fresh->check_attempts++;
            $fresh->transfer_code = $result->transferCode ?? $fresh->transfer_code;
            $fresh->gateway_status = $result->gatewayStatus ?? $fresh->gateway_status;

            switch ($result->status) {
                case TransferStatus::Succeeded:
                    if (in_array($fresh->state, [PayoutState::Queued, PayoutState::Processing, PayoutState::ReconciliationRequired, PayoutState::Reversed], true)) {
                        $this->succeeded($fresh, $result, $source);
                    } else {
                        $fresh->save();
                    }
                    break;

                case TransferStatus::Reversed:
                    if ($fresh->state === PayoutState::Succeeded) {
                        $this->reversed($fresh, $result, $source);
                    } else {
                        $fresh->save();
                    }
                    break;

                case TransferStatus::Failed:
                    if ($fresh->state->isInFlight() || $fresh->state === PayoutState::ReconciliationRequired) {
                        $fresh->next_check_at = null;
                        $fresh->failure_reason = $result->message ?? 'transfer_failed';
                        $fresh->transitionTo(PayoutState::Failed, $source, data: $result->summary());
                        $this->orders->flag($fresh->order, 'payout_failed', $fresh->getKey());
                    } else {
                        $fresh->save();
                    }
                    break;

                case TransferStatus::NeedsOtp:
                    $fresh->next_check_at = now()->addMinutes(30);
                    $fresh->failure_reason = 'Paystack is waiting for an OTP: turn off "Confirm transfers before sending" in the Paystack dashboard, then check again.';
                    if ($fresh->state !== PayoutState::ReconciliationRequired) {
                        $fresh->transitionTo(PayoutState::ReconciliationRequired, $source, data: $result->summary());
                        $this->orders->flag($fresh->order, 'payout_needs_otp', $fresh->getKey());
                    } else {
                        $fresh->save();
                    }
                    break;

                case TransferStatus::Pending:
                    $this->scheduleNext($fresh);
                    $fresh->state === PayoutState::Processing
                        ? $fresh->save()
                        : $fresh->transitionTo(PayoutState::Processing, $source, data: $result->summary());
                    break;

                case TransferStatus::NotFound:
                    // The gateway never received it (our call failed before it got there):
                    // queue it again with the same reference, which can't pay twice.
                    if ($fresh->state === PayoutState::Processing && $fresh->updated_at->lt(now()->subMinutes(10))) {
                        $fresh->next_check_at = null;
                        $fresh->transitionTo(PayoutState::Queued, $source, data: ['reason' => 'not_found_at_gateway']);
                    } else {
                        $this->scheduleNext($fresh);
                        $fresh->save();
                    }
                    break;
            }

            return $fresh;
        });
    }

    private function succeeded(Payout $payout, TransferResult $result, string $source): void
    {
        $fee = (int) ($result->feesKobo ?? 0);
        $attempt = $payout->events()->where('to_state', PayoutState::Succeeded->value)->count() + 1;

        // Payout sent (§8.5): the seller is no longer owed; the gateway balance paid it and its fee.
        $this->ledger->handle('payout', "payout:{$payout->getKey()}:$attempt", [
            Accounts::vendorPayable($payout->seller_id) => $payout->amount_kobo,
            Accounts::TRANSFER_FEES => $fee,
            Accounts::gatewayBalance($payout->gateway) => -($payout->amount_kobo + $fee),
        ], orderId: $payout->order_id, memo: 'Payout to seller');

        $payout->fees_kobo = $fee;
        $payout->completed_at = now();
        $payout->next_check_at = null;
        $payout->failure_reason = null;
        $payout->transitionTo(PayoutState::Succeeded, $source, data: $result->summary());
        $this->orders->paid($payout->order, $payout->getKey());
    }

    private function reversed(Payout $payout, TransferResult $result, string $source): void
    {
        $attempt = $payout->events()->where('to_state', PayoutState::Reversed->value)->count() + 1;

        // The gateway took the transfer back: the seller is owed again. The fee isn't returned.
        $this->ledger->handle('payout_reversal', "payout-reversal:{$payout->getKey()}:$attempt", [
            Accounts::gatewayBalance($payout->gateway) => $payout->amount_kobo,
            Accounts::vendorPayable($payout->seller_id) => -$payout->amount_kobo,
        ], orderId: $payout->order_id, memo: 'Payout reversed by the gateway');

        $payout->completed_at = null;
        $payout->transitionTo(PayoutState::Reversed, $source, data: $result->summary());
        $this->orders->reversed($payout->order, $payout->getKey());
    }

    private function scheduleNext(Payout $payout): void
    {
        $minutes = min(60, 2 ** min(6, max(1, $payout->check_attempts)));
        $payout->next_check_at = now()->addMinutes($minutes);
    }
}
