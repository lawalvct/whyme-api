<?php

use App\Modules\Catalogue\Http\Controllers\OwnerListingController;
use App\Modules\Catalogue\Http\Controllers\PublicListingController;
use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use Illuminate\Support\Facades\Route;

// Guest browsing: published listings only (UX05).
Route::prefix('listings')->name('listings.')->group(function () {
    Route::get('/', [PublicListingController::class, 'index'])->name('index');
    Route::get('{listing}', [PublicListingController::class, 'show'])->name('show');
});

// The seller's own listings. Writes go through the offline outbox with an Idempotency-Key.
Route::middleware(['auth:sanctum', EnsureAccountActive::class])->prefix('me/listings')->name('me.listings.')->group(function () {
    Route::get('/', [OwnerListingController::class, 'index'])->name('index');
    Route::post('/', [OwnerListingController::class, 'store'])->name('store');
    Route::get('{listing}', [OwnerListingController::class, 'show'])->name('show');
    Route::patch('{listing}', [OwnerListingController::class, 'update'])->name('update');
    Route::post('{listing}/submit', [OwnerListingController::class, 'submit'])->name('submit');
    Route::post('{listing}/resume', [OwnerListingController::class, 'submit'])->name('resume');
    Route::post('{listing}/pause', [OwnerListingController::class, 'pause'])->name('pause');
    Route::delete('{listing}', [OwnerListingController::class, 'destroy'])->name('destroy');
});
