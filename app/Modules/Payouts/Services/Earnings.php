<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use Illuminate\Support\Facades\DB;

/**
 * A seller's earnings (FIN03): waiting for delivery and confirmation, on hold, awaiting WHY
 * ME's release, being paid, and paid. "Eligible" is not "paid". Amounts are the seller's share
 * of what WHY ME holds per the ledger, so refunds are already taken off.
 */
class Earnings
{
    /**
     * @return array{awaiting_delivery_kobo: int, on_hold_kobo: int, awaiting_release_kobo: int, being_paid_kobo: int, paid_kobo: int}
     */
    public function totals(User $seller): array
    {
        $orders = Order::where('seller_id', $seller->getKey())
            ->whereNotNull('paid_at')
            ->whereIn('funds_state', [FundsState::Held, FundsState::ReleaseEligible, FundsState::PayoutReserved])
            ->get(['id', 'fulfilment_state', 'funds_state', 'commission_kobo', 'total_kobo', 'attention']);

        $held = DB::table('ledger_entries')
            ->where('account', Accounts::CUSTOMER_FUNDS_HELD)
            ->whereIn('order_id', $orders->pluck('id'))
            ->groupBy('order_id')
            ->pluck(DB::raw('-SUM(amount_kobo)'), 'order_id');
        $disputed = DB::table('disputes')->whereIn('active_order_id', $orders->pluck('id'))->pluck('active_order_id')->flip();

        $totals = ['awaiting_delivery_kobo' => 0, 'on_hold_kobo' => 0, 'awaiting_release_kobo' => 0, 'being_paid_kobo' => 0, 'paid_kobo' => 0];
        foreach ($orders as $order) {
            if ($order->funds_state === FundsState::PayoutReserved) {
                continue; // counted from its payout below
            }
            $kept = (int) ($held[$order->id] ?? 0);
            $share = max(0, $kept - ReleaseChecks::commissionOn($order->commission_kobo, $order->total_kobo, $kept));
            $bucket = match (true) {
                $order->funds_state === FundsState::ReleaseEligible => 'awaiting_release_kobo',
                isset($disputed[$order->id]) || $order->attention !== null || $order->fulfilment_state === FulfilmentState::Cancelled => 'on_hold_kobo',
                default => 'awaiting_delivery_kobo',
            };
            $totals[$bucket] += $share;
        }

        $totals['being_paid_kobo'] = (int) Payout::live()->where('seller_id', $seller->getKey())
            // A seller's request isn't approved yet: that money is still "awaiting release".
            ->whereNotIn('state', [PayoutState::Requested, PayoutState::Succeeded])
            ->sum('amount_kobo');
        $totals['paid_kobo'] = (int) Payout::where('seller_id', $seller->getKey())->where('state', PayoutState::Succeeded)->sum('amount_kobo');

        return $totals;
    }
}
