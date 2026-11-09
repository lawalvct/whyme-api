<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Orders\Actions\ApplyPayoutToOrder;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends a queued payout (the SendPayout job). The payout is claimed under its lock first, so
 * two workers can't both send it; the gateway calls happen after that, never inside a lock.
 * The transfer reference is the payout's ID, so sending it again never pays twice (FIN05).
 */
class ExecutePayout
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly SettlePayout $settle,
        private readonly ApplyPayoutToOrder $orders,
    ) {}

    public function handle(string $payoutId): Payout
    {
        $claimed = DB::transaction(function () use ($payoutId) {
            $payout = Payout::whereKey($payoutId)->lockForUpdate()->firstOrFail();
            if ($payout->state !== PayoutState::Queued) {
                return null; // cancelled, already sent, or another worker has it
            }
            $payout->next_check_at = now()->addMinutes(2);
            $payout->transitionTo(PayoutState::Processing, 'worker');

            return $payout;
        });
        if ($claimed === null) {
            return Payout::findOrFail($payoutId);
        }

        $gateway = $this->gateways->gateway($claimed->gateway);

        try {
            $recipient = $this->recipient($claimed);

            // Never silently reroute or overdraw: too little in this gateway's balance means finance tops up (§8.2).
            try {
                if ($gateway->balance() < $claimed->amount_kobo) {
                    return $this->needsFunding($claimed, 'The Paystack balance is lower than this payout.');
                }
            } catch (GatewayUnavailable) {
                // Can't check: the transfer itself will be refused if the balance is short.
            }

            $result = $gateway->transfer($claimed->getKey(), $claimed->amount_kobo, $recipient, 'WHY ME order '.$claimed->order->number);
        } catch (GatewayRejected $e) {
            $message = $e->getMessage();
            if (str_contains(strtolower($message), 'balance')) {
                return $this->needsFunding($claimed, $message);
            }

            return DB::transaction(function () use ($claimed, $message) {
                $fresh = Payout::whereKey($claimed->getKey())->lockForUpdate()->firstOrFail();
                $fresh->next_check_at = null;
                $fresh->failure_reason = mb_substr($message, 0, 255);
                $fresh->transitionTo(PayoutState::Failed, 'worker', data: ['gateway_message' => $fresh->failure_reason]);
                $this->orders->flag($fresh->order, 'payout_failed', $fresh->getKey());

                return $fresh;
            });
        } catch (GatewayUnavailable $e) {
            // Unknown outcome: it stays processing and reconciliation asks by our reference.
            Log::warning('Payout transfer outcome unknown; will check.', ['payout' => $claimed->getKey(), 'error' => $e->getMessage()]);

            return $claimed->fresh();
        }

        return $this->settle->apply($claimed, $result, 'worker');
    }

    /**
     * The gateway's recipient for the seller's account, created the first time (§8.6).
     *
     * @throws GatewayRejected|GatewayUnavailable
     */
    private function recipient(Payout $payout): string
    {
        $account = PayoutAccount::findOrFail($payout->payout_account_id);
        $recipients = $account->recipients ?? [];
        if (isset($recipients[$payout->gateway])) {
            return $recipients[$payout->gateway];
        }

        $code = $this->gateways->gateway($payout->gateway)->createRecipient($account->account_name, $account->account_number, $account->bank_code);
        $recipients[$payout->gateway] = $code;
        PayoutAccount::whereKey($account->getKey())->update(['recipients' => json_encode($recipients)]);

        return $code;
    }

    private function needsFunding(Payout $payout, string $message): Payout
    {
        return DB::transaction(function () use ($payout, $message) {
            $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            $fresh->next_check_at = null;
            $fresh->failure_reason = mb_substr($message, 0, 255);
            $fresh->transitionTo(PayoutState::NeedsFunding, 'worker', data: ['gateway_message' => $fresh->failure_reason]);
            $this->orders->flag($fresh->order, 'payout_needs_funding', $fresh->getKey());

            return $fresh;
        });
    }
}
