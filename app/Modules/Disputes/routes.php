<?php

use App\Modules\Disputes\Http\Controllers\DisputeController;
use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use Illuminate\Support\Facades\Route;

// Disputes on orders need the same confirmed phone as buying and chat.
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->group(function () {
    Route::post('orders/{order}/disputes', [DisputeController::class, 'store'])->middleware('throttle:disputes')->name('orders.disputes.store');

    Route::prefix('disputes')->name('disputes.')->group(function () {
        Route::get('{dispute}', [DisputeController::class, 'show'])->name('show');
        Route::post('{dispute}/statements', [DisputeController::class, 'statement'])->middleware('throttle:disputes')->name('statements.store');
        Route::post('{dispute}/withdraw', [DisputeController::class, 'withdraw'])->middleware('throttle:disputes')->name('withdraw');
    });
});
