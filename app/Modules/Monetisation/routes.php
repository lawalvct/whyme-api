<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Monetisation\Http\Controllers\BillingController;
use Illuminate\Support\Facades\Route;

// Public catalog of digital features and current prices (MON01–MON06).
Route::get('billing/catalog', [BillingController::class, 'catalog'])->name('billing.catalog');

// Website Business Center: active plans, featured placements, job credits, and checkout (PAY03).
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->prefix('me/billing')->name('me.billing.')->group(function () {
    Route::get('/', [BillingController::class, 'overview'])->name('overview');
    Route::post('purchases', [BillingController::class, 'purchase'])->middleware('throttle:orders')->name('purchases.store');
    Route::post('purchases/{purchase}/check', [BillingController::class, 'checkPurchase'])->middleware('throttle:payment-checks')->name('purchases.check');
    Route::post('keep-listings', [BillingController::class, 'keepListings'])->name('keep-listings');
});
