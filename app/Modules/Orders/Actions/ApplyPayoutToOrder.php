<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * What a payout does to its order's funds (docs/01 §8.3, STA02, STA04), called by the
 * Payouts module inside its own transaction. The order row is locked here, so a release
 * and a refund (or a new dispute) can never take the same money.
 */
class ApplyPayoutToOrder
{
    /**
     * Staff approved the release: the money is reserved for the seller's payout. A refund
     * or a dispute can't touch it from here on.
     */
    public function reserve(Order $order, string $payoutId, int $adminId): Order
    {
        $locked = $this->lock($order);
        if ($locked->funds_state !== FundsState::ReleaseEligible) {
            throw new ApiException('release_blocked', 409, data: ['checks' => ['not_release_eligible']]);
        }

        $locked->transition(FundsState::PayoutReserved, 'admin', (string) $adminId, data: ['payout_id' => $payoutId]);
        $this->save($locked);

        return $locked;
    }

    /** The release was withdrawn before any money left: eligible again. */
    public function unreserve(Order $order, string $payoutId, int $adminId, string $reason): Order
    {
        $locked = $this->lock($order);
        if ($locked->funds_state === FundsState::PayoutReserved) {
            $locked->transition(FundsState::ReleaseEligible, 'admin', (string) $adminId, data: ['payout_id' => $payoutId, 'cause' => 'release_cancelled', 'reason' => $reason]);
        }
        if (str_starts_with((string) $locked->attention, 'payout_')) {
            $locked->attention = null;
        }
        $this->save($locked);

        return $locked;
    }

    /** The transfer succeeded: the seller has been paid. */
    public function paid(Order $order, string $payoutId): Order
    {
        $locked = $this->lock($order);
        if ($locked->funds_state !== FundsState::Released) {
            $locked->transition(FundsState::Released, 'system', data: ['payout_id' => $payoutId]);
        }
        if (str_starts_with((string) $locked->attention, 'payout_')) {
            $locked->attention = null;
        }
        $this->save($locked);

        return $locked;
    }

    /** The gateway sent the money back after paying (e.g. a closed account): still owed to the seller. */
    public function reversed(Order $order, string $payoutId): Order
    {
        $locked = $this->lock($order);
        if ($locked->funds_state === FundsState::Released) {
            $locked->transition(FundsState::PayoutReserved, 'system', data: ['payout_id' => $payoutId, 'cause' => 'transfer_reversed']);
        }
        $locked->attention = 'payout_reversed';
        $this->save($locked);

        return $locked;
    }

    /**
     * Something about the payout needs finance: payout_failed, payout_needs_funding, payout_needs_otp.
     */
    public function flag(Order $order, string $attention, string $payoutId): Order
    {
        $locked = $this->lock($order);
        $locked->attention = $attention;
        $locked->logEvent('attention', null, $attention, 'system', data: ['payout_id' => $payoutId]);
        $this->save($locked);

        return $locked;
    }

    private function lock(Order $order): Order
    {
        return Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
    }

    private function save(Order $order): void
    {
        $order->version++;
        $order->save();
        OrderUpdated::dispatch($order);
    }
}
