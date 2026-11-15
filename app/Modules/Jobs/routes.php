<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Jobs\Http\Controllers\ApplicationController;
use App\Modules\Jobs\Http\Controllers\EmployerProfileController;
use App\Modules\Jobs\Http\Controllers\OwnerVacancyController;
use App\Modules\Jobs\Http\Controllers\PublicVacancyController;
use App\Modules\Jobs\Http\Controllers\SeekerController;
use Illuminate\Support\Facades\Route;

// Public job board: open, published vacancies (JOB01, JOB06).
Route::prefix('jobs')->name('jobs.')->group(function () {
    Route::get('/', [PublicVacancyController::class, 'index'])->name('index');
    Route::get('{vacancy}', [PublicVacancyController::class, 'show'])->name('show');

    Route::post('{vacancy}/apply', [ApplicationController::class, 'store'])
        ->middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class, 'throttle:applications'])
        ->name('apply');
});

// Signed links to stream a private CV document (owner or authorised employer, AT13).
Route::get('cvs/{cv}/file', [SeekerController::class, 'streamFile'])
    ->middleware('signed:relative')
    ->name('cvs.file');

Route::get('applications/{application}/cv', [ApplicationController::class, 'streamCv'])
    ->middleware('signed:relative')
    ->name('applications.cv');

// Employer centre, Job seeker profile/CVs & Applications (JOB01–JOB06, DEC18).
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePhoneVerified::class])->prefix('me')->name('me.')->group(function () {
    Route::get('employer', [EmployerProfileController::class, 'show'])->name('employer.show');
    Route::put('employer', [EmployerProfileController::class, 'save'])->name('employer.save');

    Route::prefix('vacancies')->name('vacancies.')->group(function () {
        Route::get('/', [OwnerVacancyController::class, 'index'])->name('index');
        Route::post('/', [OwnerVacancyController::class, 'store'])->name('store');
        Route::get('{vacancy}', [OwnerVacancyController::class, 'show'])->name('show');
        Route::patch('{vacancy}', [OwnerVacancyController::class, 'update'])->name('update');
        Route::post('{vacancy}/submit', [OwnerVacancyController::class, 'submit'])->name('submit');
        Route::post('{vacancy}/close', [OwnerVacancyController::class, 'close'])->name('close');
        Route::delete('{vacancy}', [OwnerVacancyController::class, 'destroy'])->name('destroy');
        Route::get('{vacancy}/applications', [ApplicationController::class, 'vacancyApplications'])->name('applications');
    });

    Route::get('seeker', [SeekerController::class, 'show'])->name('seeker.show');
    Route::put('seeker', [SeekerController::class, 'upsert'])->name('seeker.save');

    Route::prefix('cvs')->name('cvs.')->group(function () {
        Route::get('/', [SeekerController::class, 'indexCvs'])->name('index');
        Route::post('upload', [SeekerController::class, 'uploadCv'])->name('upload');
        Route::post('generate', [SeekerController::class, 'generateCv'])->name('generate');
        Route::post('{cv}/default', [SeekerController::class, 'setDefaultCv'])->name('default');
        Route::delete('{cv}', [SeekerController::class, 'destroyCv'])->name('destroy');
    });

    Route::prefix('applications')->name('applications.')->middleware('throttle:applications')->group(function () {
        Route::get('/', [ApplicationController::class, 'index'])->name('index');
        Route::get('counts', [ApplicationController::class, 'counts'])->name('counts');
        Route::get('{application}', [ApplicationController::class, 'show'])->name('show');
        Route::post('{application}/review', [ApplicationController::class, 'review'])->name('review');
        Route::post('{application}/shortlist', [ApplicationController::class, 'shortlist'])->name('shortlist');
        Route::post('{application}/accept', [ApplicationController::class, 'accept'])->name('accept');
        Route::post('{application}/reject', [ApplicationController::class, 'reject'])->name('reject');
        Route::post('{application}/withdraw', [ApplicationController::class, 'withdraw'])->name('withdraw');
    });
});
