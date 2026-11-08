<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Actions\MarkOrderPaid;
use App\Modules\Payments\Services\Payables;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class OrdersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A verified payment for an 'order' is applied by the Orders module.
        $this->app->make(Payables::class)->register('order', MarkOrderPaid::class);

        $by = fn (Request $request, string $name) => $name.':'.$request->user()?->getAuthIdentifier();
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(60)->by($by($request, 'checkout')));
        RateLimiter::for('orders', fn (Request $request) => [
            Limit::perMinute(10)->by($by($request, 'orders')),
            Limit::perHour(60)->by($by($request, 'orders-hour')),
        ]);
        // The order page re-checks a pending payment every few seconds for a little while.
        RateLimiter::for('payment-checks', fn (Request $request) => Limit::perMinute(30)->by($by($request, 'payment-checks')));
    }
}
