<?php

declare(strict_types=1);

use App\Modules\Scoreboard\Http\Controllers\RejudgeController;
use App\Modules\Scoreboard\Http\Controllers\ScoreboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('/contests/{contest}/scoreboard', [ScoreboardController::class, 'page'])->name('contests.scoreboard');
    // Session-authenticated JSON for the page's live reloads (the same audience rules as the page).
    Route::get('/api/v1/contests/{contest}/scoreboard', [ScoreboardController::class, 'json'])
        ->middleware('throttle:120,1')->name('api.contests.scoreboard');

    Route::middleware('role:teacher,admin')->prefix('teach/contests/{contest}')->name('teach.contests.')->group(function (): void {
        Route::get('/results.csv', [ScoreboardController::class, 'csv'])->name('csv');
        Route::get('/rejudge', [RejudgeController::class, 'show'])->name('rejudge');
        Route::post('/rejudge', [RejudgeController::class, 'start'])->middleware('throttle:10,1')->name('rejudge.start');
        Route::post('/rejudge/{batch}/apply', [RejudgeController::class, 'apply'])->name('rejudge.apply');
        Route::post('/rejudge/{batch}/cancel', [RejudgeController::class, 'cancel'])->name('rejudge.cancel');
    });
});
