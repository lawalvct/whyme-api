<?php

namespace App\Modules\Ledger;

use App\Modules\Ledger\Models\LedgerTransaction;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class LedgerServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable names in the audit log (top-ups are audited against their ledger transaction).
        Relation::morphMap(['ledger_transaction' => LedgerTransaction::class]);
    }
}
