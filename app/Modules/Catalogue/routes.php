<?php

use App\Modules\Catalogue\Http\Controllers\OwnerListingController;
use App\Modules\Catalogue\Http\Controllers\OwnerProfileController;
use App\Modules\Catalogue\Http\Controllers\PublicListingController;
use App\Modules\Catalogue\Http\Controllers\PublicProfileController;
use App\Modules\Catalogue\Http\Controllers\SavedListingController;
use App\Modules\Catalogue\Http\Controllers\SitemapController;
use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use Illuminate\Support\Facades\Route;

// Every published listing and seller page, for the website's sitemap.xml.
Route::get('sitemap', [SitemapController::class, 'index'])->name('sitemap');

// Guest browsing: published listings only (UX05). {listing} is the slug (or an older ID or slug).
Route::prefix('listings')->name('listings.')->group(function () {
    Route::get('/', [PublicListingController::class, 'index'])->name('index');
    Route::get('{listing}', [PublicListingController::class, 'show'])->name('show');
});

// The seller's own listings. Writes go through the offline outbox with an Idempotency-Key.
// Like everything in the seller centre, they need a phone confirmed by SMS.
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->prefix('me/listings')->name('me.listings.')->group(function () {
    Route::get('/', [OwnerListingController::class, 'index'])->name('index');
    Route::post('/', [OwnerListingController::class, 'store'])->name('store');
    Route::get('{listing}', [OwnerListingController::class, 'show'])->name('show');
    Route::patch('{listing}', [OwnerListingController::class, 'update'])->name('update');
    Route::post('{listing}/submit', [OwnerListingController::class, 'submit'])->name('submit');
    Route::post('{listing}/resume', [OwnerListingController::class, 'submit'])->name('resume');
    Route::post('{listing}/pause', [OwnerListingController::class, 'pause'])->name('pause');
    Route::delete('{listing}', [OwnerListingController::class, 'destroy'])->name('destroy');
});

// Business and provider pages (LST03, LST04).
Route::prefix('profiles')->name('profiles.')->group(function () {
    Route::get('/', [PublicProfileController::class, 'index'])->name('index');
    Route::get('{profile}', [PublicProfileController::class, 'show'])->name('show');
    Route::get('{profile}/listings', [PublicProfileController::class, 'listings'])->name('listings');
});

// The user's own profiles, one per kind: business, provider.
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->prefix('me/profiles')->name('me.profiles.')->where(['kind' => 'business|provider'])->group(function () {
    Route::get('/', [OwnerProfileController::class, 'index'])->name('index');
    Route::get('{kind}', [OwnerProfileController::class, 'show'])->name('show');
    Route::put('{kind}', [OwnerProfileController::class, 'save'])->name('save');
    Route::post('{kind}/submit', [OwnerProfileController::class, 'submit'])->name('submit');
});

// Saved items: private to the person; readable offline from the device's copy (AT05).
Route::middleware(['auth:sanctum', EnsureAccountActive::class])->prefix('me/saved')->name('me.saved.')->group(function () {
    Route::get('/', [SavedListingController::class, 'index'])->name('index');
    Route::put('{listing}', [SavedListingController::class, 'store'])->middleware('throttle:60,1')->name('store');
    Route::delete('{listing}', [SavedListingController::class, 'destroy'])->middleware('throttle:60,1')->name('destroy');
});
