<?php

declare(strict_types=1);

use App\Modules\Contests\Http\Controllers\ContestAdminController;
use App\Modules\Contests\Http\Controllers\ContestController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('/contests', [ContestController::class, 'index'])->name('contests.index');
    Route::get('/contests/{contest}', [ContestController::class, 'show'])->name('contests.show');
    Route::get('/contests/{contest}/problems/{label}', [ContestController::class, 'problem'])
        ->where('label', '[A-Z][0-9]?')->name('contests.problem');
    Route::post('/contests/{contest}/questions', [ContestController::class, 'ask'])->middleware('throttle:10,1')->name('contests.ask');

    Route::middleware('role:teacher,admin')->prefix('teach/contests')->name('teach.contests.')
        ->controller(ContestAdminController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('/{contest}', 'edit')->name('edit');
            Route::put('/{contest}', 'update')->name('update');
            Route::post('/{contest}/freeze', 'freeze')->name('freeze');
            Route::post('/{contest}/unfreeze', 'unfreeze')->name('unfreeze');
            Route::post('/{contest}/end', 'end')->name('end');
            Route::post('/{contest}/problems', 'addProblem')->name('problems');
            Route::delete('/{contest}/problems/{label}', 'removeProblem')->where('label', '[A-Z][0-9]?')->name('problems.remove');
            Route::post('/{contest}/participants/group', 'addGroup')->name('participants.group');
            Route::post('/{contest}/participants', 'addEmails')->middleware('throttle:30,1')->name('participants');
            Route::delete('/{contest}/participants/{user}', 'removeParticipant')->whereNumber('user')->name('participants.remove');
            Route::put('/{contest}/participants/{user}/extra', 'extra')->whereNumber('user')->name('participants.extra');
            Route::post('/{contest}/announcements', 'announce')->name('announce');
            Route::put('/{contest}/questions/{question}', 'answer')->name('answer');
        });
});
