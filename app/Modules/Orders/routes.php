<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Orders\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

// Buying is a critical action: it needs a phone confirmed by SMS (accounts that signed up by email confirm it first).
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->group(function () {
    Route::post('checkout/quote', [OrderController::class, 'quote'])->middleware('throttle:checkout')->name('checkout.quote');
    Route::get('me/orders', [OrderController::class, 'index'])->name('me.orders.index');
    Route::get('me/orders/counts', [OrderController::class, 'counts'])->name('me.orders.counts');

    Route::prefix('orders')->name('orders.')->group(function () {
        Route::post('/', [OrderController::class, 'store'])->middleware('throttle:orders')->name('store');
        Route::get('{order}', [OrderController::class, 'show'])->name('show');
        Route::post('{order}/pay', [OrderController::class, 'pay'])->middleware('throttle:orders')->name('pay');
        Route::post('{order}/payment/check', [OrderController::class, 'checkPayment'])->middleware('throttle:payment-checks')->name('payment.check');

        // Seller: accept or decline, sent / ready for pickup, delivered. Buyer: confirm received, cancel unpaid.
        foreach (['accept', 'decline', 'dispatch', 'complete', 'confirm', 'cancel'] as $action) {
            Route::post("{order}/$action", [OrderController::class, $action])->middleware('throttle:orders')->name($action);
        }
    });
});
