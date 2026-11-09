<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Ledger\Actions\PostTransaction;
use App\Modules\Ledger\Support\Accounts;
use App\Modules\Orders\Actions\ApplyPayoutToOrder;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Jobs\SendPayout;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\ReleaseChecks;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The release queue (docs/01 §8.3): staff with `payouts.approve` release an order's money to
 * its seller. Every approval re-runs the checks under the order's lock (STA02, STA04). Above
 * the second-approver limit a different person with `payouts.approve_high` must approve too.
 * Only a fully approved release posts the ledger and queues the transfer. A seller's
 * "Request payout" becomes this approval: the amounts are worked out again now.
 */
class ApproveRelease
{
    public function __construct(
        private readonly ReleaseChecks $checks,
        private readonly ApplyPayoutToOrder $orders,
        private readonly PostTransaction $ledger,
    ) {}

    public function approve(Order $order, Admin $staff): Payout
    {
        if (! $staff->can('payouts.approve')) {
            throw new ApiException('forbidden', 403);
        }

        $payout = DB::transaction(function () use ($order, $staff) {
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->with('seller')->firstOrFail();
            $requested = Payout::live()->where('order_id', $locked->getKey())->lockForUpdate()->first();
            if ($requested !== null && $requested->state !== PayoutState::Requested) {
                throw new ApiException('payout_exists', 409);
            }
            if ($failures = $this->checks->failures($locked)) {
                throw new ApiException('release_blocked', 409, data: ['checks' => $failures]);
            }

            $amount = $this->checks->amount($locked);
            $needsSecond = $amount > $this->checks->secondApprovalAbove();
            $account = PayoutAccount::where('user_id', $locked->seller_id)->firstOrFail();

            $payout = $requested ?? new Payout;
            $payout->forceFill([
                'order_id' => $locked->getKey(),
                'active_order_id' => $locked->getKey(),
                'seller_id' => $locked->seller_id,
                'payout_account_id' => $account->getKey(),
                'account_snapshot' => $account->snapshot(),
                // Paid from the gateway that holds this order's money, never rerouted (§8.2).
                'gateway' => $this->collectingGateway($locked),
                'amount_kobo' => $amount,
                'commission_kobo' => $this->checks->commission($locked),
                'approved_by' => $staff->getKey(),
                'approved_at' => now(),
            ]);
            $payout->transitionTo($needsSecond ? PayoutState::PendingApproval : PayoutState::Queued, 'staff', $staff->getKey(), ['amount_kobo' => $amount]);

            $this->orders->reserve($locked, $payout->getKey(), (int) $staff->getKey());
            if (! $needsSecond) {
                $this->postRelease($payout);
            }
            Audit::record('release.approved', $payout, new: ['order' => $locked->number, 'amount_kobo' => $amount, 'needs_second_approval' => $needsSecond, 'seller_requested' => $requested !== null], actor: $staff);

            return $payout;
        });

        if ($payout->state === PayoutState::Queued) {
            SendPayout::dispatch($payout->getKey());
        }

        return $payout;
    }

    /** The second approval for a large release: someone else, with `payouts.approve_high`. */
    public function approveSecond(Payout $payout, Admin $staff): Payout
    {
        if (! $staff->can('payouts.approve_high')) {
            throw new ApiException('forbidden', 403);
        }

        $changed = DB::transaction(function () use ($payout, $staff) {
            $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->state !== PayoutState::PendingApproval) {
                throw new ApiException('invalid_transition', 409);
            }
            if ((int) $fresh->approved_by === (int) $staff->getKey()) {
                throw new ApiException('second_approver_required', 409);
            }

            $order = Order::whereKey($fresh->order_id)->lockForUpdate()->with('seller')->firstOrFail();
            if ($failures = $this->checks->failures($order, reserved: true)) {
                throw new ApiException('release_blocked', 409, data: ['checks' => $failures]);
            }

            $fresh->second_approved_by = $staff->getKey();
            $fresh->second_approved_at = now();
            $fresh->transitionTo(PayoutState::Queued, 'staff', $staff->getKey());
            $this->postRelease($fresh);
            Audit::record('release.second_approved', $fresh, new: ['amount_kobo' => $fresh->amount_kobo], actor: $staff);

            return $fresh;
        });

        SendPayout::dispatch($changed->getKey());

        return $changed;
    }

    /**
     * Withdraws a release before any money left: requested by the seller, waiting for approval,
     * queued, failed, short of funds or reversed. Not while the gateway may be paying it
     * (processing, or not yet known). For a seller's request, the seller sees the reason.
     */
    public function cancel(Payout $payout, Admin $staff, string $reason): Payout
    {
        if (! $staff->can('payouts.approve')) {
            throw new ApiException('forbidden', 403);
        }

        return DB::transaction(function () use ($payout, $staff, $reason) {
            $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            $cancellable = [PayoutState::Requested, PayoutState::PendingApproval, PayoutState::Queued, PayoutState::Failed, PayoutState::NeedsFunding, PayoutState::Reversed];
            if (! in_array($fresh->state, $cancellable, true)) {
                throw new ApiException('invalid_transition', 409);
            }
            if ($fresh->state === PayoutState::Requested) {
                // Nothing was reserved or posted: only the request goes.
                $fresh->failure_reason = mb_substr($reason, 0, 255);
                $fresh->transitionTo(PayoutState::Cancelled, 'staff', $staff->getKey(), ['reason' => $reason]);
                Audit::record('payout_request.declined', $fresh, new: ['reason' => $reason], actor: $staff);
                OrderUpdated::dispatch($fresh->order);

                return $fresh;
            }

            $posted = $fresh->state !== PayoutState::PendingApproval;
            $fresh->failure_reason = mb_substr($reason, 0, 255);
            $fresh->next_check_at = null;
            $fresh->transitionTo(PayoutState::Cancelled, 'staff', $staff->getKey(), ['reason' => $reason]);

            if ($posted) {
                // Undo the release posting: the money is held for the order again.
                $this->ledger->handle('release_cancelled', 'release-cancelled:'.$fresh->getKey(), [
                    Accounts::vendorPayable($fresh->seller_id) => $fresh->amount_kobo,
                    Accounts::COMMISSION_REVENUE => $fresh->commission_kobo,
                    Accounts::CUSTOMER_FUNDS_HELD => -($fresh->amount_kobo + $fresh->commission_kobo),
                ], orderId: $fresh->order_id, memo: 'Release cancelled: '.$reason);
            }
            $this->orders->unreserve($fresh->order, $fresh->getKey(), (int) $staff->getKey(), $reason);
            Audit::record('release.cancelled', $fresh, new: ['reason' => $reason], actor: $staff);

            return $fresh;
        });
    }

    /**
     * Release (§8.5): the money stops being held for the buyer and becomes owed to the seller,
     * with WHY ME's commission (none yet) recognised as revenue.
     */
    private function postRelease(Payout $payout): void
    {
        $this->ledger->handle('release', 'release:'.$payout->getKey(), [
            Accounts::CUSTOMER_FUNDS_HELD => $payout->amount_kobo + $payout->commission_kobo,
            Accounts::vendorPayable($payout->seller_id) => -$payout->amount_kobo,
            Accounts::COMMISSION_REVENUE => -$payout->commission_kobo,
        ], orderId: $payout->order_id, memo: 'Released to seller');
    }

    private function collectingGateway(Order $order): string
    {
        return PaymentIntent::forPayable('order', $order->getKey())
            ->where('state', PaymentState::Succeeded)
            ->latest('id')
            ->value('gateway') ?? 'paystack';
    }
}
