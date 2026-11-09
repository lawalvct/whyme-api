<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Identity\Models\Admin;
use App\Modules\Payouts\Enums\PayoutState;
use App\Modules\Payouts\Jobs\SendPayout;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Finance sends a failed, unfunded or reversed payout again, after fixing the cause (topping
 * up the balance, turning off transfer OTP, the seller correcting their account). It goes with
 * the same reference, so it can never pay twice (FIN05).
 */
class RetryPayout
{
    public function handle(Payout $payout, Admin $staff): Payout
    {
        if (! $staff->can('payouts.approve')) {
            throw new ApiException('forbidden', 403);
        }

        $retried = DB::transaction(function () use ($payout, $staff) {
            $fresh = Payout::whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            if (! $fresh->state->canRetry()) {
                throw new ApiException('invalid_transition', 409);
            }
            $fresh->failure_reason = null;
            $fresh->transitionTo(PayoutState::Queued, 'staff', $staff->getKey(), ['retry' => true]);
            Audit::record('payout.retried', $fresh, actor: $staff);

            return $fresh;
        });

        SendPayout::dispatch($retried->getKey());

        return $retried;
    }
}
