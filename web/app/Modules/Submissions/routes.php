<?php

declare(strict_types=1);

use App\Modules\Submissions\Http\Controllers\PackageCheckController;
use App\Modules\Submissions\Http\Controllers\SubmissionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::post('/problems/{problem}/submissions', [SubmissionController::class, 'store'])
        ->middleware('throttle:submissions')->name('submissions.store');
    Route::post('/contests/{contest}/problems/{label}/submissions', [SubmissionController::class, 'storeContest'])
        ->where('label', '[A-Z][0-9]?')->middleware('throttle:submissions')->name('contests.submissions.store');
    Route::get('/submissions', [SubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/teach/contests/{contest}/submissions', [SubmissionController::class, 'contestFeed'])
        ->middleware('role:teacher,admin')->name('teach.contests.submissions');
    Route::get('/submissions/{submission}', [SubmissionController::class, 'show'])->name('submissions.show');

    Route::middleware('role:teacher,admin')->prefix('teach/problems/{slug}')->name('teach.problems.')
        ->controller(PackageCheckController::class)->group(function (): void {
            Route::get('/check', 'show')->name('check.show');
            Route::post('/check', 'store')->middleware('throttle:submissions')->name('check');
            Route::post('/publish', 'publish')->name('publish');
        });
});
