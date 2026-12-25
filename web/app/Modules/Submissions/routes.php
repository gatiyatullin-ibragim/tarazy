<?php

declare(strict_types=1);

use App\Modules\Submissions\Http\Controllers\SubmissionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::post('/problems/{problem}/submissions', [SubmissionController::class, 'store'])
        ->middleware('throttle:submissions')->name('submissions.store');
    Route::get('/submissions', [SubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/{submission}', [SubmissionController::class, 'show'])->name('submissions.show');
});
