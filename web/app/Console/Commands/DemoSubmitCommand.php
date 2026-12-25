<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Identity\Models\User;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Services\SubmissionIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Development tooling, outside the modules on purpose: it joins Identity (who) and Submissions (what).
 * Submits a file N times through the same intake service as the web form (used by the chaos scripts;
 * the HTTP layer on top of it is covered by feature tests). Refuses to run in production.
 */
final class DemoSubmitCommand extends Command
{
    protected $signature = 'tarazy:demo-submit {email} {problem : slug} {language} {file} {--count=1}';

    protected $description = 'Submit a source file N times as the given (demo) user';

    public function handle(SubmissionIntake $intake, ProblemCatalog $problems): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', (string) $this->argument('email'))->first();
        $problemId = $problems->publishedId((string) $this->argument('problem'));
        $file = (string) $this->argument('file');
        $source = is_file($file) ? file_get_contents($file) : false;
        if ($user === null || $problemId === null || ! is_string($source)) {
            $this->error('unknown user, problem or file');

            return self::FAILURE;
        }
        for ($i = 0; $i < max(1, (int) $this->option('count')); $i++) {
            [$s] = $intake->submit($user->id, $problemId, (string) $this->argument('language'), $source, (string) Str::uuid());
            $this->line($s->public_id);
        }

        return self::SUCCESS;
    }
}
