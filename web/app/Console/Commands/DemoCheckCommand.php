<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Identity\Models\User;
use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Problems\Services\DemoProblems;
use App\Modules\Submissions\Models\PackageCheck;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\PackageChecks;
use Illuminate\Console\Command;

/**
 * Runs the package check of every demo problem through the real judges and waits for the verdicts: proves that
 * every author solution gets its expected verdict and the validator accepts every test (brief §7). Drafts that
 * pass are published.
 */
final class DemoCheckCommand extends Command
{
    protected $signature = 'tarazy:demo-check {email : user the checks run as (teacher or admin)} {--only=* : slugs} {--timeout=900 : seconds}';

    protected $description = 'Check every demo package with the judges (needs the stack with judges running)';

    public function handle(DemoProblems $demo, ProblemAuthoring $authoring, PackageChecks $checks): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', (string) $this->argument('email'))->first();
        if ($user === null) {
            $this->error('unknown user');

            return self::FAILURE;
        }
        /** @var list<string> $only */
        $only = (array) $this->option('only');
        $started = [];
        foreach ($demo->slugs() as $slug) {
            if ($only !== [] && ! in_array($slug, $only, true)) {
                continue;
            }
            $version = $authoring->currentVersionOf($slug);
            if ($version === null) {
                $this->error("{$slug}: not installed (run tarazy:demo-problems)");

                return self::FAILURE;
            }
            $check = $checks->start($user, $version, null);
            if (is_array($check)) {
                $this->error("{$slug}: ".implode(', ', $check));

                return self::FAILURE;
            }
            $started[$slug] = [$check->id, $version];
        }
        $deadline = time() + (int) $this->option('timeout');
        $failed = 0;
        foreach ($started as $slug => [$checkId, $version]) {
            do {
                $check = PackageCheck::query()->findOrFail($checkId);
                if ($check->status !== 'running') {
                    break;
                }
                sleep(2);
            } while (time() < $deadline);
            $items = $check->items()->get()->map(fn (Submission $s): string => sprintf(
                '%s=%s%s',
                $s->package_role,
                $s->verdict === null ? $s->status->value : $s->verdict->value,
                $s->status->isFinal() && ! PackageChecks::itemPassed($s) ? '(expected '.($s->expected_verdict ?? 'OK').')' : '',
            ))->implode(' ');
            $this->line(sprintf('%-18s %-8s %s', $slug, $check->status, $items));
            if ($check->status !== 'passed') {
                $failed++;

                continue;
            }
            if ($authoring->lint($version) === []) {
                $problems = $checks->publish($user, $version, null);
                $this->line($problems === [] ? "{$slug}: published" : "{$slug}: not published: ".implode(', ', $problems));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
