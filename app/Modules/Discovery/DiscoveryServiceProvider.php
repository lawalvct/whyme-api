<?php

namespace App\Modules\Discovery;

use App\Modules\Discovery\Services\Synonyms;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class DiscoveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Synonyms::class);
    }

    public function boot(): void
    {
        // Search-as-you-type sends a request every few keystrokes; this still stops scraping.
        RateLimiter::for('search', fn (Request $request) => [
            Limit::perMinute(60)->by('search:'.($request->user('sanctum')?->getAuthIdentifier() ?? $request->ip())),
        ]);
    }
}
