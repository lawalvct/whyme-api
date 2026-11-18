<?php

namespace App\Modules\Disputes\Services;

use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/** A problem report still being decided, on either side of the order, blocks deletion. */
class DisputesAccountClosure implements AccountClosure
{
    public function blockers(User $user): array
    {
        $orders = Order::where(fn (Builder $q) => $q->where('buyer_id', $user->getKey())->orWhere('seller_id', $user->getKey()))->select('id');
        $open = Dispute::whereIn('order_id', $orders)
            ->whereNotIn('state', [DisputeState::Resolved, DisputeState::Closed])
            ->count();

        return $open > 0 ? ['disputes_open' => $open] : [];
    }

    public function close(User $user): void {}
}
