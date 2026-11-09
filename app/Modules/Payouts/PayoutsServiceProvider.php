<?php

namespace App\Modules\Payouts;

use App\Modules\Orders\Events\OrderUpdated;
use App\Modules\Payments\Events\TransferNotified;
use App\Modules\Payouts\Console\ReconcilePayouts;
use App\Modules\Payouts\Listeners\CheckNotifiedTransfer;
use App\Modules\Payouts\Listeners\WithdrawStaleRequest;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class PayoutsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable names in the audit log.
        Relation::morphMap(['payout' => Payout::class, 'payout_account' => PayoutAccount::class]);

        Event::listen(TransferNotified::class, CheckNotifiedTransfer::class);
        Event::listen(OrderUpdated::class, WithdrawStaleRequest::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcilePayouts::class]);
        }

        // Account lookups go to the bank through the gateway: a handful an hour is plenty.
        RateLimiter::for('payout-lookup', fn (Request $request) => [
            Limit::perMinute(5)->by('payout-lookup:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(20)->by('payout-lookup-hour:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
