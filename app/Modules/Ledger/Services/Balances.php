<?php

namespace App\Modules\Ledger\Services;

use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Support\Accounts;

/**
 * Account balances read from the entries (debit positive). Liability accounts such as
 * customer_funds_held are normally negative; held() turns that into the amount held.
 */
class Balances
{
    public function balance(string $account, ?string $orderId = null): int
    {
        return (int) LedgerEntry::where('account', $account)
            ->when($orderId, fn ($q, string $id) => $q->where('order_id', $id))
            ->sum('amount_kobo');
    }

    /** Money held for buyers, for one order or in total. */
    public function held(?string $orderId = null): int
    {
        return -$this->balance(Accounts::CUSTOMER_FUNDS_HELD, $orderId);
    }
}
