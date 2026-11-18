<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Identity\Contracts\AccountClosure;
use App\Modules\Identity\Models\User;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;

/**
 * Payouts and the bank account when an account is deleted. A payout still in progress blocks
 * deletion. The bank account is deleted, unless past payouts point to it: then only the last
 * four digits are kept (each payout also keeps its own snapshot for reconciliation).
 */
class PayoutsAccountClosure implements AccountClosure
{
    private const FINISHED = [PayoutState::Succeeded, PayoutState::Failed, PayoutState::Reversed, PayoutState::Cancelled];

    public function blockers(User $user): array
    {
        $open = Payout::where('seller_id', $user->getKey())->whereNotIn('state', self::FINISHED)->count();

        return $open > 0 ? ['payouts_open' => $open] : [];
    }

    public function close(User $user): void
    {
        $account = PayoutAccount::where('user_id', $user->getKey())->lockForUpdate()->first();
        if ($account === null) {
            return;
        }
        if (! Payout::where('payout_account_id', $account->getKey())->exists()) {
            $account->delete();

            return;
        }
        $account->forceFill([
            'account_number' => '******'.substr((string) $account->account_number, -4),
            'recipients' => [],
            'verified_at' => null,
        ])->save();
    }
}
