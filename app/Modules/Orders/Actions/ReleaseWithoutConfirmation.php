<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Staff move an order whose buyer never answered into the release queue (DEC07, STA03).
 * It is not a release: the order still needs the queue's checks and approvals (funding,
 * verified seller, second approver). Needs a written reason, checked again under the lock,
 * and is refused while a reported problem is open. The order's history says WHY ME did it.
 */
class ReleaseWithoutConfirmation
{
    public function handle(Order $order, Admin $admin, string $reason): Order
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ApiException::field('reason_required', 'reason');
        }

        $changed = DB::transaction(function () use ($order, $admin, $reason) {
            $fresh = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->attention !== ChangeOrderState::BUYER_SILENT
                || $fresh->funds_state !== FundsState::Held
                || $fresh->fulfilment_state !== FulfilmentState::CompletionSubmitted) {
                throw new ApiException('invalid_transition', 409);
            }
            if ($fresh->hasActiveDispute()) {
                throw new ApiException('dispute_open', 409);
            }

            $old = ['fulfilment_state' => $fresh->fulfilment_state->value, 'funds_state' => $fresh->funds_state->value];
            $data = ['action' => 'staff_release', 'cause' => 'buyer_silent'];
            $fresh->transition(FulfilmentState::Completed, 'admin', (string) $admin->getKey(), $reason, $data);
            $fresh->transition(FundsState::ReleaseEligible, 'admin', (string) $admin->getKey(), $reason, $data);
            $fresh->logEvent('attention', ChangeOrderState::BUYER_SILENT, 'cleared', 'admin', (string) $admin->getKey(), $reason);
            $fresh->attention = null;
            $fresh->version++;
            $fresh->save();

            Audit::record('order.released_without_buyer', $fresh, old: $old, new: ['funds_state' => 'release_eligible', 'reason' => $reason], actor: $admin);

            return $fresh;
        });

        OrderUpdated::dispatch($changed);

        return $changed;
    }
}
