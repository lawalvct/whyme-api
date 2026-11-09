<?php

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A gateway webhook said something about a transfer (a seller payout). The Payouts module
 * listens and re-checks the transfer through the gateway's API; the webhook alone proves nothing.
 */
class TransferNotified
{
    use Dispatchable;

    public function __construct(
        public readonly string $gateway,
        public readonly string $reference,
    ) {}
}
