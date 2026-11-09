<?php

namespace App\Modules\Payouts\Listeners;

use App\Modules\Payments\Events\TransferNotified;
use App\Modules\Payouts\Actions\CheckPayout;
use App\Modules\Payouts\Models\Payout;

/**
 * A transfer webhook arrived: re-check that payout through the gateway's API.
 */
class CheckNotifiedTransfer
{
    public function __construct(private readonly CheckPayout $check) {}

    public function handle(TransferNotified $event): void
    {
        $payout = Payout::where('gateway', $event->gateway)->whereKey($event->reference)->first();
        if ($payout !== null) {
            $this->check->handle($payout, 'webhook');
        }
    }
}
