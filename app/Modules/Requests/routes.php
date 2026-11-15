<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Requests\Http\Controllers\ServiceRequestController;
use Illuminate\Support\Facades\Route;

// Requesting a service or acting on a request needs a phone confirmed by SMS.
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->group(function () {
    Route::get('me/requests', [ServiceRequestController::class, 'index'])->name('me.requests.index');
    Route::get('me/requests/counts', [ServiceRequestController::class, 'counts'])->name('me.requests.counts');

    Route::prefix('requests')->name('requests.')->group(function () {
        Route::post('/', [ServiceRequestController::class, 'store'])->middleware('throttle:requests')->name('store');
        Route::get('{serviceRequest}', [ServiceRequestController::class, 'show'])->name('show');

        foreach (['accept', 'decline', 'start', 'complete', 'confirm', 'cancel'] as $action) {
            Route::post("{serviceRequest}/$action", [ServiceRequestController::class, $action])->middleware('throttle:requests')->name($action);
        }

        Route::post('{serviceRequest}/quotes', [ServiceRequestController::class, 'sendQuote'])->middleware('throttle:requests')->name('quotes.store');
        Route::post('{serviceRequest}/quotes/{quote}/accept', [ServiceRequestController::class, 'acceptQuote'])->middleware('throttle:requests')->name('quotes.accept');
        Route::post('{serviceRequest}/quotes/{quote}/decline', [ServiceRequestController::class, 'declineQuote'])->middleware('throttle:requests')->name('quotes.decline');
        Route::post('{serviceRequest}/pay', [ServiceRequestController::class, 'pay'])->middleware('throttle:requests')->name('pay');
    });
});
