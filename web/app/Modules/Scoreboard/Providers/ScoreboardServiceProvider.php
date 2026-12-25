<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Providers;

use App\Modules\Contests\Contracts\ContestObserver;
use App\Modules\Scoreboard\Broadcasting\ContestChannel;
use App\Modules\Scoreboard\Services\Cells;
use App\Modules\Scoreboard\Services\Live;
use App\Modules\Scoreboard\Services\Standings;
use App\Modules\Submissions\Contracts\SubmissionObserver;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

final class ScoreboardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Cells::class);
        $this->app->singleton(Standings::class);
        $this->app->singleton(Live::class);
        // The scoreboard listens to submissions and contests without them depending on it.
        $this->app->tag([Cells::class], [SubmissionObserver::SUBMISSION_OBSERVERS, ContestObserver::CONTEST_OBSERVERS]);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
        Broadcast::channel('contests.{publicId}.{audience}', ContestChannel::class);
    }
}
