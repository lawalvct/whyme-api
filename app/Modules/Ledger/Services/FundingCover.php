<?php

namespace App\Modules\Ledger\Services;

use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Support\Accounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Does the money at a gateway cover what WHY ME owes through it? (G06, docs/01 §8.5)
 *
 * The gateway holds what buyers paid less its fee, but WHY ME owes buyers (held) and sellers
 * (released, not yet paid) the full amounts. WHY ME pays the fees (DEC09), so it must top the
 * gateway up from its own money; otherwise a payout is quietly paid with other buyers' money.
 * Cover = money at the gateway − owed to buyers − owed to sellers. Below zero is a shortfall.
 */
class FundingCover
{
    /**
     * @return array{gateway: string, at_gateway_kobo: int, owed_buyers_kobo: int, owed_sellers_kobo: int, cover_kobo: int, top_ups_kobo: int, fees_kobo: int, commission_kobo: int}
     */
    public function for(string $gateway): array
    {
        // Orders whose money this gateway collected: what is owed on them is owed from here.
        $orders = DB::table('payment_intents')
            ->where('payable_type', 'order')
            ->where('gateway', $gateway)
            ->where('state', 'succeeded')
            ->select('payable_id');

        $atGateway = $this->sum(LedgerEntry::where('account', Accounts::gatewayBalance($gateway)));
        $owedBuyers = -$this->sum(LedgerEntry::where('account', Accounts::CUSTOMER_FUNDS_HELD)->whereIn('order_id', $orders));
        $owedSellers = -$this->sum(LedgerEntry::where('account', 'like', 'vendor_payable:%')->whereIn('order_id', $orders));

        return [
            'gateway' => $gateway,
            'at_gateway_kobo' => $atGateway,
            'owed_buyers_kobo' => $owedBuyers,
            'owed_sellers_kobo' => $owedSellers,
            'cover_kobo' => $atGateway - $owedBuyers - $owedSellers,
            'top_ups_kobo' => -$this->sum(LedgerEntry::where('account', Accounts::platformFunding($gateway))),
            // What WHY ME has paid this gateway: checkout fees (less what buyers bore on refunds) and transfer fees.
            'fees_kobo' => $this->sum(LedgerEntry::where('account', Accounts::PROCESSING_FEES)->whereIn('order_id', $orders))
                + $this->sum(LedgerEntry::where('account', Accounts::TRANSFER_FEES)->whereIn('order_id', $orders)),
            'commission_kobo' => -$this->sum(LedgerEntry::where('account', Accounts::COMMISSION_REVENUE)->whereIn('order_id', $orders)),
        ];
    }

    /**
     * Gateways that have money in the ledger, plus Paystack (the first one).
     *
     * @return list<string>
     */
    public function gateways(): array
    {
        $known = LedgerEntry::where('account', 'like', 'gateway_balance:%')->distinct()->pluck('account')
            ->map(fn (string $account) => substr($account, strlen('gateway_balance:')));

        return $known->push('paystack')->unique()->sort()->values()->all();
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    private function sum($query): int
    {
        return (int) $query->sum('amount_kobo');
    }
}
