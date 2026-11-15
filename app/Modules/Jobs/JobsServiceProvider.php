<?php

namespace App\Modules\Jobs;

use App\Modules\Jobs\Models\Application;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class JobsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::morphMap([
            'job_application' => Application::class,
        ]);

        RateLimiter::for('applications', fn (Request $request) => [
            Limit::perMinute(15)->by('applications:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(60)->by('applications-hour:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
