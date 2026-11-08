<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Messaging\Http\Controllers\ConversationController;
use Illuminate\Support\Facades\Route;

// Chat is a critical action: it needs a phone confirmed by SMS (accounts that signed up by email confirm it first).
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->group(function () {
    Route::get('me/conversations', [ConversationController::class, 'index'])->name('me.conversations.index');
    Route::get('me/conversations/unread', [ConversationController::class, 'unread'])->name('me.conversations.unread');

    Route::prefix('conversations')->name('conversations.')->group(function () {
        Route::post('/', [ConversationController::class, 'store'])->middleware('throttle:conversations')->name('store');
        Route::get('{conversation}', [ConversationController::class, 'show'])->name('show');
        Route::get('{conversation}/messages', [ConversationController::class, 'messages'])->name('messages');
        Route::post('{conversation}/messages', [ConversationController::class, 'send'])->middleware('throttle:messages')->name('send');
        Route::post('{conversation}/read', [ConversationController::class, 'read'])->name('read');
    });
});
