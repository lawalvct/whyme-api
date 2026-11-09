<?php

namespace App\Modules\Payouts\Listeners;

use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Support\Facades\DB;

/**
 * A seller's "Request payout" is for the money as it was when they asked. If the order stops
 * being ready for release (the buyer reports a problem, a refund starts), the request goes:
 * once it's ready again the seller sees the new amounts and asks again.
 */
class WithdrawStaleRequest
{
    public function handle(OrderUpdated $event): void
    {
        if ($event->order->funds_state === FundsState::ReleaseEligible) {
            return;
        }
        $request = Payout::live()->where('order_id', $event->order->getKey())->where('state', PayoutState::Requested)->first();
        if ($request === null) {
            return;
        }

        DB::transaction(function () use ($request) {
            $order = Order::whereKey($request->order_id)->lockForUpdate()->first();
            $fresh = Payout::whereKey($request->getKey())->lockForUpdate()->first();
            if ($order === null || $fresh?->state !== PayoutState::Requested || $order->funds_state === FundsState::ReleaseEligible) {
                return;
            }
            $fresh->transitionTo(PayoutState::Cancelled, 'system', data: ['cause' => 'order_changed', 'funds_state' => $order->funds_state->value]);
        });
    }
}
