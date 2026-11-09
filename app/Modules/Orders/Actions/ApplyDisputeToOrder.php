<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\FulfilmentState;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Platform\Exceptions\ApiException;

/**
 * What a dispute does to its order (DSP03, DSP04), called by the Disputes module inside
 * its own transaction. The order row is locked here, so a dispute and a confirmation
 * (or a release) can't both win (STA04).
 */
class ApplyDisputeToOrder
{
    /** Funds states a dispute can still be opened in: before any money has left. */
    private const DISPUTABLE = [FundsState::Held, FundsState::ReleaseEligible];

    /**
     * Opening a dispute: the money goes (back) to held, so nothing can be released.
     */
    public function hold(Order $order, User $buyer, string $disputeId): Order
    {
        $locked = $this->lock($order);

        if ($locked->buyer_id !== $buyer->getKey()) {
            throw new ApiException('forbidden', 403);
        }
        if ($locked->paid_at === null || ! in_array($locked->funds_state, self::DISPUTABLE, true)) {
            throw new ApiException('dispute_not_allowed', 409);
        }

        if ($locked->funds_state === FundsState::ReleaseEligible) {
            $locked->transition(FundsState::Held, 'buyer', $buyer->getKey(), data: ['dispute_id' => $disputeId, 'cause' => 'dispute_opened']);
        }
        $locked->logEvent('dispute', null, 'open', 'buyer', $buyer->getKey(), data: ['dispute_id' => $disputeId]);
        $locked->version++;
        $locked->save();

        return $locked;
    }

    /**
     * The buyer withdrew the report: back to where it was. Money the buyer had already
     * confirmed becomes eligible for release again, unless staff must look first.
     */
    public function withdrawn(Order $order, User $buyer, string $disputeId): Order
    {
        $locked = $this->lock($order);
        $locked->logEvent('dispute', 'open', 'withdrawn', 'buyer', $buyer->getKey(), data: ['dispute_id' => $disputeId]);
        if ($this->confirmedAndClear($locked)) {
            $locked->transition(FundsState::ReleaseEligible, 'buyer', $buyer->getKey(), data: ['dispute_id' => $disputeId, 'cause' => 'dispute_withdrawn']);
        }
        $locked->version++;
        $locked->save();

        return $locked;
    }

    /**
     * Staff's decision (DSP04). States change here; the money itself moves later, through
     * the refund and release steps, which re-check everything at that moment.
     *
     * @param  'refund_full'|'refund_partial'|'release'|'rework'  $outcome
     */
    public function resolve(Order $order, string $outcome, ?int $refundKobo, int $adminId, string $note, string $disputeId): Order
    {
        $locked = $this->lock($order);
        $data = ['dispute_id' => $disputeId, 'outcome' => $outcome, 'refund_kobo' => $refundKobo];
        $admin = (string) $adminId;

        switch ($outcome) {
            case 'release':
                if ($locked->fulfilment_state === FulfilmentState::Cancelled) {
                    throw new ApiException('invalid_outcome', 409);
                }
                if ($locked->fulfilment_state !== FulfilmentState::Completed) {
                    // Staff decided the seller delivered: the completion condition is met (STA02).
                    $locked->transition(FulfilmentState::Completed, 'admin', $admin, $note, $data);
                }
                $locked->transition(FundsState::ReleaseEligible, 'admin', $admin, $note, $data);
                break;

            case 'refund_full':
                if ($locked->fulfilment_state !== FulfilmentState::Cancelled) {
                    $locked->transition(FulfilmentState::Cancelled, 'admin', $admin, $note, $data);
                    $locked->cancelled_at = now();
                }
                $locked->transition(FundsState::RefundReserved, 'admin', $admin, $note, $data);
                $locked->attention = 'refund_due';
                break;

            case 'refund_partial':
                if ($locked->fulfilment_state !== FulfilmentState::Completed) {
                    $locked->transition(FulfilmentState::Completed, 'admin', $admin, $note, $data);
                }
                $locked->transition(FundsState::RefundReserved, 'admin', $admin, $note, $data);
                $locked->attention = 'refund_due';
                break;

            case 'rework':
                // The seller corrects or redoes it; the buyer confirms afterwards. Money stays held.
                if (in_array($locked->fulfilment_state, [FulfilmentState::Cancelled, FulfilmentState::Paid], true)) {
                    throw new ApiException('invalid_outcome', 409);
                }
                if ($locked->fulfilment_state !== FulfilmentState::Accepted) {
                    $locked->transition(FulfilmentState::Accepted, 'admin', $admin, $note, $data);
                }
                if ($locked->funds_state !== FundsState::Held) {
                    $locked->transition(FundsState::Held, 'admin', $admin, $note, $data);
                }
                break;
        }

        $locked->logEvent('dispute', 'open', 'resolved', 'admin', $admin, $note, $data);
        $locked->version++;
        $locked->save();

        return $locked;
    }

    private function confirmedAndClear(Order $order): bool
    {
        return $order->fulfilment_state === FulfilmentState::Completed
            && $order->funds_state === FundsState::Held
            && $order->attention === null;
    }

    private function lock(Order $order): Order
    {
        return Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
    }
}
