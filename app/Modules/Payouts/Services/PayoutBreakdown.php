<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;

/**
 * What the seller receives for an order, and why: the sale, anything refunded to the buyer,
 * WHY ME's commission, and the Paystack fees WHY ME pays (owner's decision DEC09: WHY ME pays
 * the checkout fee and the transfer fee, so neither comes off the seller's money). Shown to the
 * seller before "Request payout" and to staff before "Approve release".
 */
class PayoutBreakdown
{
    /**
     * @return array{sale_kobo: int, refunded_kobo: int, commission_kobo: int, commission_bps: int, processing_fee_kobo: int, transfer_fee_kobo: int, you_receive_kobo: int, final: bool, bank: array{bank_name: string, account_last4: string, account_name: string}|null}
     */
    public function for(Order $order): array
    {
        $refunds = Refund::forPayable('order', $order->getKey())->where('state', RefundState::Succeeded)->get(['amount_kobo', 'fee_kobo']);
        $refunded = (int) $refunds->sum('amount_kobo');
        $kept = max(0, $order->total_kobo - $refunded);

        // Once WHY ME approved the release the amounts are fixed on the payout; before that they
        // follow the order (a refund in between lowers them).
        $payout = Payout::where('order_id', $order->getKey())
            ->whereNotIn('state', [PayoutState::Requested, PayoutState::Cancelled])
            ->latest('created_at')
            ->first();
        $commission = $payout?->commission_kobo ?? ReleaseChecks::commissionOn($order->commission_kobo, $order->total_kobo, $kept);
        $receive = $payout?->amount_kobo ?? max(0, $kept - $commission);

        // Paystack's checkout fee, less the part buyers bore on their refunds: what WHY ME pays.
        $checkoutFee = (int) PaymentIntent::forPayable('order', $order->getKey())
            ->where('state', PaymentState::Succeeded)
            ->latest('id')
            ->value('fees_kobo');
        $account = $payout === null ? PayoutAccount::where('user_id', $order->seller_id)->first()?->snapshot() : $payout->account_snapshot;

        return [
            'sale_kobo' => $order->total_kobo,
            'refunded_kobo' => $refunded,
            'commission_kobo' => $commission,
            /** The commission rate when the order was placed, in basis points (100 = 1%). */
            'commission_bps' => $order->subtotal_kobo > 0 ? (int) round($order->commission_kobo * 10_000 / $order->subtotal_kobo) : 0,
            /** Paystack's checkout fee, paid by WHY ME. */
            'processing_fee_kobo' => max(0, $checkoutFee - (int) $refunds->sum('fee_kobo')),
            /** Paystack's transfer fee, paid by WHY ME: the actual fee once paid, an estimate before. */
            'transfer_fee_kobo' => $payout?->fees_kobo ?? self::transferFee($receive),
            'you_receive_kobo' => $receive,
            /** True once WHY ME approved the release: the amounts won't change. */
            'final' => $payout !== null,
            'bank' => $account === null ? null : [
                'bank_name' => (string) ($account['bank_name'] ?? ''),
                'account_last4' => (string) ($account['account_last4'] ?? ''),
                'account_name' => (string) ($account['account_name'] ?? ''),
            ],
        ];
    }

    /** Paystack's published fee for sending this much (config `whyme.payments.paystack.transfer_fees_kobo`). */
    public static function transferFee(int $amountKobo): int
    {
        if ($amountKobo <= 0) {
            return 0;
        }
        foreach ((array) config('whyme.payments.paystack.transfer_fees_kobo', []) as [$upTo, $fee]) {
            if ($upTo === null || $amountKobo <= $upTo) {
                return (int) $fee;
            }
        }

        return 0;
    }
}
