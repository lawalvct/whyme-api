<?php

namespace App\Modules\Requests;

use App\Modules\Requests\Models\ServiceRequest;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class RequestsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::morphMap([
            'service_request' => ServiceRequest::class,
        ]);

        RateLimiter::for('requests', fn (Request $request) => [
            Limit::perMinute(15)->by('requests:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(90)->by('requests-hour:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
