<?php

namespace App\Modules\Messaging;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class MessagingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Normal chatting stays well under these; a script spamming sellers doesn't.
        RateLimiter::for('messages', fn (Request $request) => [
            Limit::perMinute(30)->by('messages:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(300)->by('messages-hour:'.$request->user()?->getAuthIdentifier()),
        ]);
        RateLimiter::for('conversations', fn (Request $request) => [
            Limit::perHour(60)->by('conversations:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
