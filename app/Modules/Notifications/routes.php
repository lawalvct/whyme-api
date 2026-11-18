<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

// The signed-in person's notifications (NOT01, NOT02). No phone check: everyone gets their inbox.
Route::middleware(['auth:sanctum', EnsureAccountActive::class])->prefix('me')->name('me.')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/unread', [NotificationController::class, 'unread'])->name('notifications.unread');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::get('notification-preferences', [NotificationController::class, 'preferences'])->name('notification-preferences.show');
    Route::put('notification-preferences', [NotificationController::class, 'updatePreferences'])->name('notification-preferences.update');
});
