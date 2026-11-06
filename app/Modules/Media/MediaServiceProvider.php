<?php

namespace App\Modules\Media;

use App\Modules\Media\Services\MediaUrls;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class MediaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MediaUrls::class);
    }

    public function boot(): void
    {
        // Disk space is the cost here. Generous for a seller adding many listings at
        // once after being offline; tight enough to stop a script filling the disk.
        RateLimiter::for('uploads', fn (Request $request) => [
            Limit::perHour(120)->by('uploads-user:'.$request->user()?->getAuthIdentifier()),
            Limit::perDay(400)->by('uploads-user-day:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
