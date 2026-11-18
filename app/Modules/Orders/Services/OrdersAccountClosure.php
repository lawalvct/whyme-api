<?php

namespace App\Modules\Orders\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Orders when an account is deleted. Paid orders that are not finished, and any money WHY ME still
 * holds, block deletion. Unpaid orders are cancelled (a payment that lands later is held and
 * flagged for staff, see MarkOrderPaid). Finished orders stay for refunds and accounting, with
 * the buyer's delivery directions removed.
 */
class OrdersAccountClosure implements AccountClosure
{
    private const MONEY_OPEN = [FundsState::Held, FundsState::ReleaseEligible, FundsState::PayoutReserved, FundsState::RefundReserved];

    public function blockers(User $user): array
    {
        $open = $this->involving($user)
            ->where(function (Builder $q) {
                $q->whereNotIn('fulfilment_state', [FulfilmentState::AwaitingPayment, FulfilmentState::Completed, FulfilmentState::Cancelled])
                    ->orWhereIn('funds_state', self::MONEY_OPEN);
            })
            ->count();

        return $open > 0 ? ['orders_open' => $open] : [];
    }

    public function close(User $user): void
    {
        $this->involving($user)
            ->where('fulfilment_state', FulfilmentState::AwaitingPayment)
            ->lockForUpdate()
            ->get()
            ->each(function (Order $order) use ($user) {
                $order->forceFill([
                    'fulfilment_state' => FulfilmentState::Cancelled,
                    'cancelled_at' => now(),
                    'version' => $order->version + 1,
                ])->save();
                $order->logEvent('fulfilment', FulfilmentState::AwaitingPayment->value, FulfilmentState::Cancelled->value, 'system', $user->getKey(), 'account_deleted');
            });

        Order::where('buyer_id', $user->getKey())->whereNotNull('delivery_details')->update(['delivery_details' => null]);
    }

    /** @return Builder<Order> */
    private function involving(User $user): Builder
    {
        return Order::where(fn (Builder $q) => $q->where('buyer_id', $user->getKey())->orWhere('seller_id', $user->getKey()));
    }
}
