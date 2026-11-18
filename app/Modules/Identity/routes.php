<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\PhoneVerificationController;
use App\Modules\Identity\Http\Controllers\TermsController;
use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Platform\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

// Sign-in responses carry tokens, so they are never stored for idempotent replay.
Route::prefix('auth')->name('auth.')->withoutMiddleware(EnsureIdempotency::class)->group(function () {
    Route::post('otp', [AuthController::class, 'requestOtp'])->middleware('throttle:otp')->name('otp');
    Route::post('otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:auth')->name('otp.verify');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth')->name('register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth')->name('login');
    Route::post('password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:auth')->name('password.reset');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum')->name('logout');
});

Route::get('terms/{type}', TermsController::class)
    ->whereIn('type', TermsVersion::TYPES)
    ->name('terms.show');

Route::middleware(['auth:sanctum', EnsureAccountActive::class])->prefix('me')->name('me.')->group(function () {
    Route::get('/', [MeController::class, 'show'])->name('show');
    Route::patch('/', [MeController::class, 'update'])->name('update');
    Route::post('password', [MeController::class, 'changePassword'])->middleware('throttle:auth')->name('password');
    Route::get('deletion', [MeController::class, 'deletion'])->name('deletion');
    // POST, not DELETE: the password goes in the body, never in a URL.
    Route::post('deletion', [MeController::class, 'destroy'])->middleware('throttle:auth')->name('destroy');
    Route::post('terms/accept', [MeController::class, 'acceptTerms'])->middleware('throttle:60,1')->name('terms.accept');
    // Turning on selling or services is part of the seller centre: it needs a confirmed phone.
    Route::post('capabilities', [MeController::class, 'activateCapability'])->middleware(EnsurePhoneVerified::class)->name('capabilities.store');
    // Confirm the phone by SMS (accounts that signed up with a code by email).
    Route::post('phone/code', [PhoneVerificationController::class, 'send'])->middleware('throttle:phone-code')->name('phone.code');
    Route::post('phone/verify', [PhoneVerificationController::class, 'verify'])->middleware('throttle:phone-check')->name('phone.verify');
});
