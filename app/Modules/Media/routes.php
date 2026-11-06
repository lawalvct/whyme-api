<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Media\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', EnsureAccountActive::class])->group(function () {
    Route::post('uploads', [UploadController::class, 'store'])->middleware('throttle:uploads')->name('uploads.store');
    Route::get('me/uploads/{upload}', [UploadController::class, 'show'])->name('me.uploads.show');
});

// Signed links (see MediaUrls) let <img> tags load private sizes without auth headers.
Route::get('uploads/{upload}/{variant}', [UploadController::class, 'variant'])
    ->middleware('signed:relative')
    ->whereIn('variant', ['large', 'medium', 'thumb'])
    ->name('uploads.variant');
