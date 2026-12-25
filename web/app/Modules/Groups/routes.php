<?php

declare(strict_types=1);

use App\Modules\Groups\Http\Controllers\GroupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified', 'role:teacher,admin'])->prefix('teach/groups')->name('teach.groups.')
    ->controller(GroupController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{group}', 'show')->name('show');
        Route::put('/{group}', 'update')->name('update');
        Route::delete('/{group}', 'destroy')->name('destroy');
        Route::post('/{group}/members', 'addMembers')->middleware('throttle:30,1')->name('members');
        Route::delete('/{group}/members/{member}', 'removeMember')->whereNumber('member')->name('members.remove');
    });
