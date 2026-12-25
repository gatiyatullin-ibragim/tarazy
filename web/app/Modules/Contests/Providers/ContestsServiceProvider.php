<?php

declare(strict_types=1);

namespace App\Modules\Contests\Providers;

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\EloquentContests;
use Illuminate\Support\ServiceProvider;

final class ContestsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EloquentContests::class);
        $this->app->singleton(ContestDirectory::class, EloquentContests::class);
        $this->app->singleton(ContestAdmin::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
    }
}
