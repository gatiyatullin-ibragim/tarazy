<?php

declare(strict_types=1);

use App\Modules\Problems\Http\Controllers\AuthoringController;
use App\Modules\Problems\Http\Controllers\ProblemController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('/problems', [ProblemController::class, 'index'])->name('problems.index');
    Route::get('/problems/{problem}', [ProblemController::class, 'show'])->name('problems.show');

    Route::middleware('role:teacher,admin')->prefix('teach/problems')->name('teach.problems.')->controller(AuthoringController::class)
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('/import', 'import')->middleware('throttle:10,1')->name('import');
            Route::post('/preview', 'preview')->middleware('throttle:60,1')->name('preview');
            Route::get('/{slug}', 'edit')->name('edit');
            Route::put('/{slug}', 'update')->name('update');
            Route::put('/{slug}/catalogue', 'catalogue')->name('catalogue');
            Route::post('/{slug}/draft', 'newDraft')->name('draft');
            Route::delete('/{slug}/draft', 'discard')->name('discard');
            Route::post('/{slug}/tests', 'uploadTests')->middleware('throttle:20,1')->name('tests');
            Route::post('/{slug}/tests/add', 'addTest')->name('tests.add');
            Route::put('/{slug}/samples', 'samples')->name('samples');
            Route::put('/{slug}/subtasks', 'subtasks')->name('subtasks');
            Route::post('/{slug}/solutions', 'saveSolution')->name('solutions');
            Route::delete('/{slug}/solutions/{name}', 'deleteSolution')->name('solutions.delete');
        });
});
