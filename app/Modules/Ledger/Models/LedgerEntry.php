<?php

namespace App\Modules\Ledger\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a ledger transaction: debit positive, credit negative.
 */
#[Fillable(['ledger_transaction_id', 'account', 'order_id', 'amount_kobo', 'currency', 'created_at'])]
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'ledger_transaction_id');
    }
}
