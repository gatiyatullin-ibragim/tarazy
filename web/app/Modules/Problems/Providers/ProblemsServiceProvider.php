<?php

declare(strict_types=1);

namespace App\Modules\Problems\Providers;

use App\Modules\Problems\Console\DemoProblemsCommand;
use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Problems\Services\Authoring;
use App\Modules\Problems\Services\EloquentProblemCatalog;
use App\Modules\Problems\Services\Package\PackageFormat;
use App\Support\MessageValidator;
use App\Support\ObjectStore;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class ProblemsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProblemCatalog::class, EloquentProblemCatalog::class);
        $this->app->singleton(ProblemAuthoring::class, Authoring::class);
        $this->app->singleton(Authoring::class);
        $this->app->singleton(PackageFormat::class, fn ($app) => new PackageFormat(
            $app->make(MessageValidator::class),
            array_map(fn (mixed $v): string => is_string($v) ? $v : '', (array) config('judge.languages')),
        ));
        $this->app->singleton(ObjectStore::class, fn ($app) => new ObjectStore(
            $app->make(Factory::class),
            config()->string('judge.s3.endpoint'),
            config()->string('judge.s3.region'),
            config()->string('judge.s3.bucket'),
            config()->string('judge.s3.key_id'),
            config()->string('judge.s3.secret'),
        ));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([DemoProblemsCommand::class]);
        }
    }
}
