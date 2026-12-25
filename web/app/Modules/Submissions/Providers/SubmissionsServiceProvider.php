<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Providers;

use App\Modules\Problems\Contracts\SolvedStatus;
use App\Modules\Submissions\Broadcasting\SubmissionChannel;
use App\Modules\Submissions\Console\OutboxRelayCommand;
use App\Modules\Submissions\Console\ReconcileCommand;
use App\Modules\Submissions\Console\ResultsCommand;
use App\Modules\Submissions\Contracts\ContestSubmissions;
use App\Modules\Submissions\Contracts\Rejudges;
use App\Modules\Submissions\Services\ContestJudging;
use App\Modules\Submissions\Services\SubmissionSolvedStatus;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class SubmissionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SolvedStatus::class, SubmissionSolvedStatus::class);
        $this->app->singleton(ContestJudging::class);
        $this->app->singleton(ContestSubmissions::class, ContestJudging::class);
        $this->app->singleton(Rejudges::class, ContestJudging::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([OutboxRelayCommand::class, ResultsCommand::class, ReconcileCommand::class]);
        }

        RateLimiter::for('submissions', fn (Request $r) => Limit::perMinute(config()->integer('judge.submissions_per_minute'))
            ->by(is_scalar($id = $r->user()?->getAuthIdentifier()) ? "user:{$id}" : 'ip:'.$r->ip()));

        Broadcast::channel('submissions.{publicId}', SubmissionChannel::class);
    }
}
