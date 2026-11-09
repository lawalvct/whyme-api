<?php

namespace App\Modules\Disputes;

use App\Modules\Disputes\Models\Dispute;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class DisputesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A stable name in the audit log.
        Relation::morphMap(['dispute' => Dispute::class]);

        RateLimiter::for('disputes', fn (Request $request) => [
            Limit::perMinute(20)->by('disputes:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(120)->by('disputes-hour:'.$request->user()?->getAuthIdentifier()),
        ]);
    }
}
