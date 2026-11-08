<?php

use App\Modules\Payments\Http\Controllers\WebhookController;
use App\Modules\Payments\Services\Gateways;
use App\Modules\Platform\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

// Gateway webhooks: /api/webhooks/{gateway}, outside /v1 because the gateways, not our apps, call them.
Route::post('webhooks/{gateway}', WebhookController::class)
    ->whereIn('gateway', Gateways::ENABLED)
    ->withoutMiddleware(EnsureIdempotency::class)
    ->middleware('throttle:webhooks')
    ->name('webhooks.gateway');
