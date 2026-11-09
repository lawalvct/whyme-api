<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payments\Services\Payables;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Staff with `refunds.approve` send money back to the buyer (PAY08, DSP05): through the
 * gateway and transaction that collected it, never more than is left on that payment, with
 * a reason, and audited. The payable (the order) reserves the money first and can refuse,
 * e.g. while a dispute is still open.
 *
 * Approving is not refunding: the refund is "requested" until the gateway confirms it.
 */
class StartRefund
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly Payables $payables,
        private readonly CheckRefund $check,
    ) {}

    public function handle(PaymentIntent $intent, int $amountKobo, string $reason, ?string $customerNote, Admin $staff): Refund
    {
        $refund = DB::transaction(function () use ($intent, $amountKobo, $reason, $customerNote, $staff) {
            $locked = PaymentIntent::whereKey($intent->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->state !== PaymentState::Succeeded) {
                throw new ApiException('refund_not_allowed', 409);
            }
            if ($amountKobo < 1 || $amountKobo > $this->refundable($locked)) {
                throw ApiException::field('refund_amount_invalid', 'amount_kobo');
            }
            $fee = $this->feeShare($locked, $amountKobo);
            if ($amountKobo - $fee < 1) {
                throw ApiException::field('refund_amount_invalid', 'amount_kobo');
            }

            $refund = new Refund;
            $refund->forceFill([
                'payment_intent_id' => $locked->getKey(),
                'payable_type' => $locked->payable_type,
                'payable_id' => $locked->payable_id,
                'gateway' => $locked->gateway,
                'amount_kobo' => $amountKobo,
                'fee_kobo' => $fee,
                'currency' => $locked->currency,
                'reason' => $reason,
                'customer_note' => $customerNote,
                'approved_by' => $staff->getKey(),
            ])->save();
            $refund->events()->create(['to_state' => RefundState::Requested->value, 'source' => 'staff', 'data' => ['approved_by' => $staff->getKey()], 'created_at' => now()]);

            $this->payables->refundHandler($locked->payable_type)->refundRequested($refund);
            Audit::record('refund.requested', $refund, new: ['amount_kobo' => $amountKobo, 'fee_kobo' => $fee, 'to_buyer_kobo' => $amountKobo - $fee, 'reason' => $reason, 'payment' => $locked->getKey()], actor: $staff);

            return $refund;
        });

        // The gateway call happens after the reservation is committed, never inside a lock.
        try {
            $result = $this->gateways->gateway($refund->gateway)->refund($intent, $refund);
        } catch (GatewayUnavailable $e) {
            report($e);
            // Unknown outcome: reconciliation looks it up by our reference shortly.
            $refund->next_check_at = now()->addMinutes(2);
            $refund->save();

            return $refund;
        } catch (GatewayRejected $e) {
            return DB::transaction(function () use ($refund, $e) {
                $locked = Refund::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
                $locked->failure_reason = mb_substr($e->getMessage(), 0, 255);
                $locked->transitionTo(RefundState::Failed, 'staff', ['gateway_message' => $locked->failure_reason]);
                $this->payables->refundHandler($locked->payable_type)->refundFailed($locked);

                return $locked;
            });
        }

        return $this->check->apply($refund, $result, 'staff');
    }

    /**
     * The part of Paystack's checkout fee that goes with this refund: Paystack keeps it, and the
     * buyer bears it (DEC09). In proportion to the amount, and never more than Paystack charged
     * on the payment across all its refunds.
     */
    public function feeShare(PaymentIntent $intent, int $amountKobo): int
    {
        $fees = (int) $intent->fees_kobo;
        $paid = (int) $intent->paid_amount_kobo;
        if ($fees <= 0 || $paid <= 0 || $amountKobo <= 0) {
            return 0;
        }

        $already = (int) Refund::where('payment_intent_id', $intent->getKey())
            ->where('state', '!=', RefundState::Failed)
            ->sum('fee_kobo');
        $share = intdiv($fees * min($amountKobo, $paid) + intdiv($paid, 2), $paid);

        return max(0, min($share, $fees - $already));
    }

    /** What is still left to refund on this payment: paid, less every refund that isn't failed. */
    public function refundable(PaymentIntent $intent): int
    {
        $reserved = Refund::where('payment_intent_id', $intent->getKey())
            ->where('state', '!=', RefundState::Failed)
            ->sum('amount_kobo');

        return max(0, (int) $intent->paid_amount_kobo - (int) $reserved);
    }
}
