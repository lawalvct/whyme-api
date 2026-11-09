<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\ReleaseChecks;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The seller's "Request payout" (owner's decision): after seeing the commission, the Paystack
 * fees WHY ME pays and what they'll receive, the seller asks WHY ME to release the order's
 * money. Staff still approve it in the release queue, re-checking everything; nothing is
 * reserved or sent here. Asking twice returns the first request.
 */
class RequestPayout
{
    public function __construct(private readonly ReleaseChecks $checks) {}

    public function handle(User $seller, Order $order): Payout
    {
        if ($order->seller_id !== $seller->getKey()) {
            throw new ApiException('forbidden', 403);
        }
        if ($live = Payout::live()->where('order_id', $order->getKey())->first()) {
            return $live;
        }

        try {
            $payout = DB::transaction(function () use ($seller, $order) {
                $locked = Order::whereKey($order->getKey())->lockForUpdate()->with('seller')->firstOrFail();
                if ($failures = $this->checks->failures($locked)) {
                    throw new ApiException('release_blocked', 409, data: ['checks' => $failures]);
                }

                $account = PayoutAccount::where('user_id', $seller->getKey())->firstOrFail();
                $payout = new Payout;
                $payout->forceFill([
                    'order_id' => $locked->getKey(),
                    'active_order_id' => $locked->getKey(),
                    'seller_id' => $seller->getKey(),
                    'payout_account_id' => $account->getKey(),
                    'account_snapshot' => $account->snapshot(),
                    'gateway' => PaymentIntent::forPayable('order', $locked->getKey())->where('state', PaymentState::Succeeded)->latest('id')->value('gateway') ?? 'paystack',
                    // As shown to the seller; staff approval recomputes it in case anything changed.
                    'amount_kobo' => $this->checks->amount($locked),
                    'commission_kobo' => $this->checks->commission($locked),
                    'requested_at' => now(),
                ]);
                $payout->transitionTo(PayoutState::Requested, 'seller', $seller->getKey(), ['amount_kobo' => $payout->amount_kobo]);
                Audit::record('payout.requested', $payout, new: ['order' => $locked->number, 'amount_kobo' => $payout->amount_kobo], actor: $seller);

                return $payout;
            });
        } catch (UniqueConstraintViolationException) {
            return Payout::live()->where('order_id', $order->getKey())->firstOrFail();
        }

        OrderUpdated::dispatch($order->fresh());

        return $payout;
    }
}
