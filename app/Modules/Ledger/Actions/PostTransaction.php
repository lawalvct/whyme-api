<?php

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Models\LedgerTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes one balanced ledger transaction (FIN02). The key makes it happen once:
 * posting the same key again returns the first transaction and writes nothing.
 */
class PostTransaction
{
    /**
     * @param  array<string, int>  $lines  account => kobo, debit positive and credit negative
     */
    public function handle(
        string $kind,
        string $key,
        array $lines,
        ?string $orderId = null,
        ?string $paymentIntentId = null,
        ?string $memo = null,
        string $currency = 'NGN',
    ): LedgerTransaction {
        $lines = array_filter($lines, fn (int $amount) => $amount !== 0);
        if (count($lines) < 2 || array_sum($lines) !== 0) {
            throw new InvalidArgumentException("Ledger transaction $key does not balance.");
        }

        if ($existing = LedgerTransaction::where('key', $key)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($kind, $key, $lines, $orderId, $paymentIntentId, $memo, $currency) {
                $now = now();
                $transaction = LedgerTransaction::create([
                    'kind' => $kind, 'key' => $key, 'order_id' => $orderId,
                    'payment_intent_id' => $paymentIntentId, 'memo' => $memo, 'created_at' => $now,
                ]);

                foreach ($lines as $account => $amount) {
                    LedgerEntry::create([
                        'ledger_transaction_id' => $transaction->getKey(), 'account' => $account,
                        'order_id' => $orderId, 'amount_kobo' => $amount, 'currency' => $currency, 'created_at' => $now,
                    ]);
                }

                return $transaction;
            });
        } catch (UniqueConstraintViolationException) {
            return LedgerTransaction::where('key', $key)->firstOrFail();
        }
    }
}
