<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Refund;

/**
 * What a paid-for thing (an order) does as its refund moves along. Each method runs
 * inside the transaction that changes the refund, under the refund's row lock.
 */
interface TracksRefunds
{
    /** Staff approved a refund: reserve the money (or refuse, e.g. while a dispute is open). */
    public function refundRequested(Refund $refund): void;

    /** The gateway processed it: post the ledger and update the payable. Runs once per refund. */
    public function refunded(Refund $refund): void;

    /** The gateway couldn't refund: the money is back in its balance and staff must act. */
    public function refundFailed(Refund $refund): void;

    /** The gateway needs the buyer's bank account to finish. */
    public function refundNeedsAttention(Refund $refund): void;
}
