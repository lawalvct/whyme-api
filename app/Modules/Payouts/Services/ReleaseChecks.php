<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Platform\Services\Settings;

/**
 * Can this order's money go to the seller now? (STA02, FIN05) Verified collection, a
 * fulfilled order the buyer (or staff) accepted, nothing disputed or being refunded, nothing
 * flagged, an eligible seller and a checked bank account. Shown in the release queue and
 * re-run under the order's lock at every approval, so a dispute opened a second earlier wins.
 */
class ReleaseChecks
{
    public function __construct(
        private readonly Balances $balances,
        private readonly Settings $settings,
    ) {}

    /**
     * Reasons the release can't happen; empty when it can.
     *
     * @param  bool  $reserved  the money is already reserved by this release (second approval)
     * @return list<string>
     */
    public function failures(Order $order, bool $reserved = false): array
    {
        $failures = [];
        $expected = $reserved ? FundsState::PayoutReserved : FundsState::ReleaseEligible;

        if ($order->funds_state !== $expected || $order->paid_at === null) {
            $failures[] = 'not_release_eligible';
        }
        if ($order->hasActiveDispute()) {
            $failures[] = 'dispute_open';
        }
        if (Refund::forPayable('order', $order->getKey())->whereIn('state', [RefundState::Requested, RefundState::Processing, RefundState::NeedsAttention])->exists()) {
            $failures[] = 'refund_open';
        }
        if ($order->attention !== null && ! str_starts_with($order->attention, 'payout_')) {
            $failures[] = 'needs_staff';
        }

        $seller = $order->seller;
        if ($seller === null || $seller->isSuspended()) {
            $failures[] = 'seller_suspended';
        } elseif ($this->settings->get('payouts.require_verified_seller', true) && ! $this->sellerVerified($order)) {
            $failures[] = 'seller_not_verified';
        }

        $account = PayoutAccount::where('user_id', $order->seller_id)->first();
        if ($account === null) {
            $failures[] = 'no_payout_account';
        } elseif ($account->inCoolingOff()) {
            $failures[] = 'payout_account_cooling_off';
        }

        if ($this->amount($order) <= 0) {
            $failures[] = 'nothing_to_release';
        }

        return $failures;
    }

    /** The seller's share: what is still held for the order, less WHY ME's commission on it. */
    public function amount(Order $order): int
    {
        return $this->balances->held($order->getKey()) - $this->commission($order);
    }

    /**
     * The commission on what is still held: the order's commission (fixed when it was placed),
     * scaled down after a partial refund so it is never charged on money returned to the buyer.
     */
    public function commission(Order $order): int
    {
        return self::commissionOn($order->commission_kobo, $order->total_kobo, $this->balances->held($order->getKey()));
    }

    public static function commissionOn(int $commissionKobo, int $totalKobo, int $keptKobo): int
    {
        if ($commissionKobo <= 0 || $totalKobo <= 0 || $keptKobo <= 0) {
            return 0;
        }

        return (int) min($commissionKobo, intdiv($commissionKobo * min($keptKobo, $totalKobo) + intdiv($totalKobo, 2), $totalKobo));
    }

    /** Above this, a second person with `payouts.approve_high` must approve too (§8.3). */
    public function secondApprovalAbove(): int
    {
        return (int) $this->settings->get('payouts.second_approval_above_kobo', 50_000_000);
    }

    private function sellerVerified(Order $order): bool
    {
        $capability = $order->kind->requiredCapability();

        return UserCapability::where('user_id', $order->seller_id)
            ->where('capability', $capability ?? Capability::Vendor)
            ->where('verification_state', VerificationState::Verified)
            ->exists();
    }
}
