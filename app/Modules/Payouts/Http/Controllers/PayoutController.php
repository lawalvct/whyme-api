<?php

namespace App\Modules\Payouts\Http\Controllers;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Actions\RequestPayout;
use App\Modules\Payouts\Actions\SavePayoutAccount;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Http\Requests\PayoutAccountRequest;
use App\Modules\Payouts\Http\Resources\PayoutAccountResource;
use App\Modules\Payouts\Http\Resources\SellerPayoutResource;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\Earnings;
use App\Modules\Payouts\Services\PayoutBreakdown;
use App\Modules\Payouts\Services\ReleaseChecks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A seller's payouts (FIN03, FIN04): the bank account they're paid into, what they've earned
 * and what WHY ME has paid them.
 */
class PayoutController
{
    /**
     * Banks a payout can go to, as `{ code, name }`, alphabetical.
     */
    public function banks(SavePayoutAccount $accounts): JsonResponse
    {
        $banks = collect($accounts->banks())
            ->map(fn (string $name, string $code) => ['code' => (string) $code, 'name' => $name])
            ->sortBy('name')
            ->values()
            ->all();

        return response()->json(['data' => $banks]);
    }

    /**
     * The seller's payout account (masked), or `null` when there isn't one yet.
     */
    public function account(Request $request): JsonResponse
    {
        $account = PayoutAccount::where('user_id', $request->user()->getKey())->first();

        return response()->json(['data' => $account ? PayoutAccountResource::make($account) : null]);
    }

    /**
     * The bank's name for an account, to show before the seller confirms it. Nothing is saved.
     */
    public function lookup(PayoutAccountRequest $request, SavePayoutAccount $accounts): JsonResponse
    {
        $name = $accounts->lookup($request->user(), $request->validated('bank_code'), $request->validated('account_number'));

        return response()->json(['data' => ['account_name' => $name]]);
    }

    /**
     * Sends the code that confirms adding or changing the payout account.
     */
    public function code(Request $request, OtpService $otp): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $otp->sendToAccount($user, OtpPurpose::PayoutAccount, $request->ip())]);
    }

    /**
     * Saves the payout account after checking the code and the account name with the bank.
     * A change waits a cooling-off period before the next payout.
     */
    public function save(PayoutAccountRequest $request, SavePayoutAccount $accounts): JsonResponse
    {
        $account = $accounts->handle(
            $request->user(),
            $request->validated('bank_code'),
            $request->validated('account_number'),
            $request->validated('code'),
        );

        // Always 200, added or changed, so clients see one response shape.
        return PayoutAccountResource::make($account)->response()->setStatusCode(200);
    }

    /**
     * Earnings by where the money is, and the latest payouts, newest first.
     */
    public function earnings(Request $request, Earnings $earnings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payouts = Payout::where('seller_id', $user->getKey())
            // A request that was withdrawn or declined before approval never became a payout.
            ->where(fn ($q) => $q->where('state', '!=', PayoutState::Cancelled)->orWhereNotNull('approved_at'))
            ->with('order')
            ->latest('created_at')
            ->limit(30)
            ->get();

        return response()->json(['data' => [
            'totals' => $earnings->totals($user),
            'payouts' => SellerPayoutResource::collection($payouts),
        ]]);
    }

    /**
     * Seller: what they'll receive for a paid order, and why: the sale, refunds, WHY ME's
     * commission, the Paystack fees WHY ME pays, and the bank account it goes to. `can_request`
     * says whether "Request payout" is open; `blockers` lists what stops it.
     */
    public function payout(Request $request, string $order, PayoutBreakdown $breakdown, ReleaseChecks $checks): JsonResponse
    {
        $found = $this->sellerOrder($request->user(), $order);

        return response()->json(['data' => $this->payoutView($found, $breakdown, $checks)]);
    }

    /**
     * Seller: asks WHY ME to release this order's money, after seeing the breakdown. WHY ME
     * staff approve it (checking everything again); asking twice changes nothing.
     */
    public function requestPayout(Request $request, string $order, RequestPayout $action, PayoutBreakdown $breakdown, ReleaseChecks $checks): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $found = $this->sellerOrder($user, $order);
        $action->handle($user, $found);

        return response()->json(['data' => $this->payoutView($found->fresh(), $breakdown, $checks)]);
    }

    private function sellerOrder(User $user, string $order): Order
    {
        return Order::where('seller_id', $user->getKey())->whereNotNull('paid_at')->with('seller')->findOrFail($order);
    }

    /**
     * @return array{sale_kobo: int, refunded_kobo: int, commission_kobo: int, commission_bps: int, processing_fee_kobo: int, transfer_fee_kobo: int, you_receive_kobo: int, final: bool, bank: array{bank_name: string, account_last4: string, account_name: string}|null, request: array{state: string, requested_at: string|null}|null, can_request: bool, blockers: list<string>}
     */
    private function payoutView(Order $order, PayoutBreakdown $breakdown, ReleaseChecks $checks): array
    {
        $live = Payout::live()->where('order_id', $order->getKey())->first();
        $blockers = $live === null && $order->funds_state === FundsState::ReleaseEligible ? $checks->failures($order, funding: false) : [];
        if ($live === null && $order->funds_state !== FundsState::ReleaseEligible) {
            $blockers = ['not_release_eligible'];
        }

        return $breakdown->for($order) + [
            /** The seller's request while WHY ME hasn't approved it yet. */
            'request' => $live?->state === PayoutState::Requested ? ['state' => $live->state->value, 'requested_at' => $live->requested_at?->toIso8601String()] : null,
            'can_request' => $live === null && $blockers === [],
            /** Why the seller can't ask yet: not_release_eligible, dispute_open, refund_open, needs_staff, seller_suspended, seller_not_verified, no_payout_account, payout_account_cooling_off, nothing_to_release. */
            'blockers' => array_values($blockers),
        ];
    }
}
