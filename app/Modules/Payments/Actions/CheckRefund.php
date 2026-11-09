<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Data\RefundResult;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payments\Services\Payables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the gateway where an open refund stands and applies the answer (PAY08). Used after
 * staff start a refund, by webhooks and by reconciliation, so the same rules decide.
 * "Processed" is the only answer that makes a refund succeeded; the payable (the order)
 * then posts the ledger in the same transaction, once.
 */
class CheckRefund
{
    /** A refund the gateway has never heard of this long after we asked is treated as not created. */
    private const NOT_FOUND_AFTER_MINUTES = 10;

    public function __construct(
        private readonly Gateways $gateways,
        private readonly Payables $payables,
    ) {}

    /**
     * @param  'staff'|'webhook'|'reconcile'  $source
     */
    public function handle(Refund $refund, string $source): Refund
    {
        if (! $refund->state->isOpen()) {
            return $refund;
        }

        try {
            $result = $this->gateways->gateway($refund->gateway)->findRefund($refund->getKey());
        } catch (GatewayUnavailable $e) {
            Log::warning('Refund check failed; will retry.', ['refund' => $refund->getKey(), 'error' => $e->getMessage()]);

            return DB::transaction(function () use ($refund) {
                $locked = $this->lock($refund);
                if ($locked->state->isOpen()) {
                    $this->scheduleNext($locked);
                    $locked->save();
                }

                return $locked;
            });
        }

        return $this->apply($refund, $result, $source);
    }

    /**
     * Applies a gateway answer (from creating the refund, or from asking about it).
     *
     * @param  'staff'|'webhook'|'reconcile'  $source
     */
    public function apply(Refund $refund, RefundResult $result, string $source): Refund
    {
        return DB::transaction(function () use ($refund, $result, $source) {
            $locked = $this->lock($refund);
            if (! $locked->state->isOpen()) {
                return $locked; // another check got there first
            }

            $locked->last_checked_at = now();
            $locked->check_attempts++;
            $locked->gateway_refund_id = $result->refundId ?? $locked->gateway_refund_id;
            $locked->gateway_status = $result->gatewayStatus ?? $locked->gateway_status;
            $locked->expected_at = $result->expectedAt ?? $locked->expected_at;
            $handler = $this->payables->refundHandler($locked->payable_type);

            switch ($result->status) {
                case RefundStatus::Processed:
                    $locked->completed_at = $result->refundedAt ?? now();
                    $locked->next_check_at = null;
                    $locked->transitionTo(RefundState::Succeeded, $source, $result->summary());
                    $handler->refunded($locked);
                    break;

                case RefundStatus::Failed:
                    $locked->next_check_at = null;
                    $locked->failure_reason = 'gateway_failed';
                    $locked->transitionTo(RefundState::Failed, $source, $result->summary());
                    $handler->refundFailed($locked);
                    break;

                case RefundStatus::NeedsAttention:
                    $this->scheduleNext($locked);
                    if ($locked->state !== RefundState::NeedsAttention) {
                        $locked->transitionTo(RefundState::NeedsAttention, $source, $result->summary());
                        $handler->refundNeedsAttention($locked);
                    } else {
                        $locked->save();
                    }
                    break;

                case RefundStatus::Pending:
                case RefundStatus::Processing:
                    $this->scheduleNext($locked);
                    $locked->state === RefundState::Processing
                        ? $locked->save()
                        : $locked->transitionTo(RefundState::Processing, $source, $result->summary());
                    break;

                case RefundStatus::NotFound:
                    if ($locked->state === RefundState::Requested && $locked->created_at->lt(now()->subMinutes(self::NOT_FOUND_AFTER_MINUTES))) {
                        // Our request never reached the gateway: nothing was refunded, staff can try again.
                        $locked->next_check_at = null;
                        $locked->failure_reason = 'not_created';
                        $locked->transitionTo(RefundState::Failed, $source, ['reason' => 'not_found_at_gateway']);
                        $handler->refundFailed($locked);
                    } else {
                        $this->scheduleNext($locked);
                        $locked->save();
                    }
                    break;
            }

            return $locked;
        });
    }

    /**
     * Backs off from 2 to 60 minutes. Refunds can take days at the bank, so there's no cut-off:
     * an open refund keeps being checked until the gateway gives a final answer.
     */
    private function scheduleNext(Refund $refund): void
    {
        $refund->last_checked_at = now();
        $minutes = min(60, 2 ** min(6, max(1, $refund->check_attempts)));
        $refund->next_check_at = now()->addMinutes($minutes);
    }

    private function lock(Refund $refund): Refund
    {
        return Refund::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
    }
}
