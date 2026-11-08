<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Console\ReconcilePayments;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Payments\Services\Payables;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Gateways::class, fn ($app) => new Gateways($app));
        $this->app->singleton(Payables::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ReconcilePayments::class]);
        }

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by('webhooks:'.$request->ip()));
    }
}
