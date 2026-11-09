<?php

namespace App\Modules\Disputes\Actions;

use App\Modules\Disputes\Enums\DisputeOutcome;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Actions\ApplyDisputeToOrder;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The buyer says the problem is sorted. Only the buyer, only while it's active, and
 * only from the version they were looking at. Withdrawing twice changes nothing.
 */
class WithdrawDispute
{
    public function __construct(private readonly ApplyDisputeToOrder $orders) {}

    public function handle(User $buyer, Dispute $dispute, int $version): Dispute
    {
        $changed = DB::transaction(function () use ($buyer, $dispute, $version) {
            $fresh = Dispute::whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->opened_by !== $buyer->getKey()) {
                throw new ApiException('forbidden', 403);
            }
            if ($fresh->outcome === DisputeOutcome::Withdrawn) {
                return null;
            }
            if ($fresh->version !== $version) {
                throw new ApiException('conflict', 409);
            }
            if (! $fresh->state->isActive()) {
                throw new ApiException('dispute_closed', 409);
            }

            $fresh->transition(DisputeState::Closed, 'buyer', $buyer->getKey(), 'withdrawn');
            $fresh->outcome = DisputeOutcome::Withdrawn;
            $fresh->resolved_at = now();
            $fresh->version++;
            $fresh->save();

            $this->orders->withdrawn($fresh->order, $buyer, $fresh->getKey());

            return $fresh;
        });

        if ($changed === null) {
            return $dispute->fresh();
        }

        OrderUpdated::dispatch($changed->order);

        return $changed;
    }
}
