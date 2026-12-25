<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\MessageValidator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MessageValidator::class, fn (): MessageValidator => new MessageValidator(config()->string('judge.contracts_dir')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
