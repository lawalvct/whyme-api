<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

/**
 * Telescope is a local debugging tool here: it is a dev dependency, and
 * AppServiceProvider registers it only when APP_ENV=local. Production
 * monitoring is Sentry and Pulse (docs/01).
 */
class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Telescope lets everyone in when APP_ENV=local. Outside local nobody passes,
     * in case this provider is ever loaded there by mistake.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', fn ($user = null): bool => false);
    }
}
