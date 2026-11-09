<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\VerificationState;
use App\Modules\Identity\Models\UserCapability;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Ledger\Services\FundingCover;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Platform\Services\Settings;

/**
 * Can this order's money go to the seller now? (STA02, FIN05) Verified collection, a
 * fulfilled order the buyer (or staff) accepted, nothing disputed or being refunded, nothing
 * flagged, an eligible seller and a checked bank account. Shown in the release queue and
 * re-run under the order's lock at every approval, so a dispute opened a second earlier wins.
 * Staff approvals also need the gateway's money to cover what WHY ME owes through it.
 */
class ReleaseChecks
{
    public function __construct(
        private readonly Balances $balances,
        private readonly Settings $settings,
        private readonly FundingCover $funding,
    ) {}

    /**
     * Reasons the release can't happen; empty when it can.
     *
     * @param  bool  $reserved  the money is already reserved by this release (second approval)
     * @param  bool  $funding  include the funding check (staff approvals; a seller's request doesn't depend on it)
     * @return list<string>
     */
    public function failures(Order $order, bool $reserved = false, bool $funding = true): array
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
        } elseif ($funding && $this->fundingShortfall($order) > 0) {
            $failures[] = 'funding_short';
        }

        return $failures;
    }

    /**
     * How much WHY ME must top the gateway up before this release can be paid without using
     * money held for other buyers or owed to other sellers (G06, DEC09). The release turns
     * the commission into WHY ME's own money and the transfer costs the transfer fee, so:
     * shortfall = transfer fee − (cover + commission), when positive.
     */
    public function fundingShortfall(Order $order): int
    {
        $cover = $this->funding->for($this->gatewayOf($order))['cover_kobo'];

        return max(0, PayoutBreakdown::transferFee($this->amount($order)) - $cover - $this->commission($order));
    }

    /** The gateway that collected this order's money: its payout goes from there, never rerouted (§8.2). */
    public function gatewayOf(Order $order): string
    {
        return PaymentIntent::forPayable('order', $order->getKey())
            ->where('state', PaymentState::Succeeded)
            ->latest('id')
            ->value('gateway') ?? 'paystack';
    }

    /**
     * Why this release needs a second approver, or null (§8.3, DEC24): above the per-order
     * limit, or taking the seller's releases in any 24 hours above the daily limit, so
     * splitting one deal into several orders can't avoid the second approver.
     *
     * @return 'order_limit'|'daily_limit'|null
     */
    public function secondApprovalReason(Order $order, int $amount, ?string $exceptPayoutId = null): ?string
    {
        if ($amount > $this->secondApprovalAbove()) {
            return 'order_limit';
        }
        $recent = (int) Payout::where('seller_id', $order->seller_id)
            ->where('approved_at', '>=', now()->subDay())
            ->where('state', '!=', PayoutState::Cancelled)
            ->when($exceptPayoutId, fn ($q, string $id) => $q->whereKeyNot($id))
            ->sum('amount_kobo');

        return $recent + $amount > $this->dailySecondApprovalAbove() ? 'daily_limit' : null;
    }

    /** Above this, released to one seller in any 24 hours, a second approver is needed. */
    public function dailySecondApprovalAbove(): int
    {
        return (int) $this->settings->get('payouts.daily_second_approval_above_kobo', 50_000_000);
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
