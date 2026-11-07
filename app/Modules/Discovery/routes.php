<?php

use App\Modules\Discovery\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

// Open to guests (UX05). Throttled per IP: each search is a full-text query.
Route::prefix('search')->name('search.')->middleware('throttle:search')->group(function () {
    Route::get('listings', [SearchController::class, 'listings'])->name('listings');
    Route::get('profiles', [SearchController::class, 'profiles'])->name('profiles');
});
