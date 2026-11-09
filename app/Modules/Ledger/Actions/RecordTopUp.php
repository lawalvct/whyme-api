<?php

namespace App\Modules\Ledger\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Ledger\Models\LedgerTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;

/**
 * Records WHY ME's own money sent into a gateway balance (a top-up), so the fees WHY ME pays
 * are covered without touching money held for buyers or owed to sellers (G06, DEC09).
 *
 * Senior finance only (`payouts.approve_high`): a top-up recorded without the money really
 * arriving would let releases through that the gateway balance can't pay for. Each bank
 * reference can be recorded once, and every top-up is audited.
 */
class RecordTopUp
{
    public function __construct(private readonly PostTransaction $ledger) {}

    public function handle(string $gateway, int $amountKobo, string $reference, ?string $note, Admin $staff): LedgerTransaction
    {
        if (! $staff->can('payouts.approve_high')) {
            throw new ApiException('forbidden', 403);
        }
        $reference = trim($reference);
        if ($amountKobo <= 0 || $reference === '' || mb_strlen($reference) > 80) {
            throw new ApiException('validation_failed', 422);
        }

        $key = 'top-up:'.$gateway.':'.mb_strtolower($reference);
        if (LedgerTransaction::where('key', $key)->exists()) {
            throw new ApiException('top_up_exists', 409);
        }

        $transaction = $this->ledger->handle(
            kind: 'top_up',
            key: $key,
            lines: [
                Accounts::gatewayBalance($gateway) => $amountKobo,
                Accounts::platformFunding($gateway) => -$amountKobo,
            ],
            memo: mb_substr('Top-up '.$reference.($note ? ': '.$note : ''), 0, 255),
        );
        Audit::record('funding.top_up', $transaction, new: ['gateway' => $gateway, 'amount_kobo' => $amountKobo, 'reference' => $reference, 'note' => $note], actor: $staff);

        return $transaction;
    }
}
