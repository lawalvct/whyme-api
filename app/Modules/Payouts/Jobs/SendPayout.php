<?php

namespace App\Modules\Payouts\Jobs;

use App\Modules\Payouts\Actions\ExecutePayout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one approved payout. Queued after the approval commits; running twice is harmless
 * because the payout is claimed under its lock and only a queued payout is sent.
 */
class SendPayout implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $payoutId)
    {
        $this->afterCommit();
    }

    public function handle(ExecutePayout $execute): void
    {
        $execute->handle($this->payoutId);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }
}
