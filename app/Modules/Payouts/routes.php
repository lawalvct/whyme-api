<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Payouts\Http\Controllers\PayoutController;
use Illuminate\Support\Facades\Route;

// A seller's bank account and earnings: private, with a confirmed phone.
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->group(function () {
    Route::get('banks', [PayoutController::class, 'banks'])->name('banks.index');
    Route::get('me/earnings', [PayoutController::class, 'earnings'])->name('me.earnings');

    // Seller: the payout breakdown for one order, and "Request payout".
    Route::get('orders/{order}/payout', [PayoutController::class, 'payout'])->name('orders.payout.show');
    Route::post('orders/{order}/payout', [PayoutController::class, 'requestPayout'])->middleware('throttle:orders')->name('orders.payout.request');

    Route::prefix('me/payout-account')->name('me.payout-account.')->group(function () {
        Route::get('/', [PayoutController::class, 'account'])->name('show');
        Route::post('lookup', [PayoutController::class, 'lookup'])->middleware('throttle:payout-lookup')->name('lookup');
        Route::post('code', [PayoutController::class, 'code'])->middleware('throttle:phone-code')->name('code');
        Route::put('/', [PayoutController::class, 'save'])->middleware('throttle:payout-lookup')->name('save');
    });
});
