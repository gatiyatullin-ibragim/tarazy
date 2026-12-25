<?php

declare(strict_types=1);

namespace App\Modules\Groups\Providers;

use App\Modules\Groups\Contracts\GroupDirectory;
use App\Modules\Groups\Services\Groups;
use Illuminate\Support\ServiceProvider;

final class GroupsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Groups::class);
        $this->app->singleton(GroupDirectory::class, Groups::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
    }
}
