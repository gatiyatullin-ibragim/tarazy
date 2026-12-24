<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\Admin\RoleController;
use App\Modules\Identity\Http\Controllers\Admin\UserController;
use App\Modules\Identity\Http\Controllers\LocaleController;
use App\Modules\Identity\Http\Controllers\Settings\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function (): void {
    Route::post('/locale', LocaleController::class)->middleware('throttle:20,1')->name('locale');

    Route::middleware(['auth', 'verified'])->group(function (): void {
        Route::get('/settings/profile', [SettingsController::class, 'profile'])->name('settings.profile');
        Route::get('/settings/security', [SettingsController::class, 'security'])
            ->middleware('password.confirm')->name('settings.security');

        Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function (): void {
            Route::get('/users', [UserController::class, 'index'])->name('users');
            Route::post('/users/{user}/roles', [RoleController::class, 'store'])->name('roles.store');
            Route::delete('/users/{user}/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
        });
    });
});
