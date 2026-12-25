<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The reconciliation query of PLAN.md R2: counts that must be zero once the system is idle.
 * Exit code 1 if any is not, so scripts (chaos tests, monitoring) can use it directly.
 */
final class ReconcileCommand extends Command
{
    protected $signature = 'tarazy:reconcile {--idle=60 : seconds after which pending work counts as stuck} {--json}';

    protected $description = 'Check that every submission reached a final state exactly once';

    public function handle(): int
    {
        $idle = max(0, (int) $this->option('idle'));
        $checks = [
            'outbox_unpublished' => DB::scalar('SELECT count(*) FROM outbox WHERE published_at IS NULL AND created_at < now() - make_interval(secs => ?)', [$idle]),
            'submissions_not_final' => DB::scalar("SELECT count(*) FROM submissions WHERE status NOT IN ('judged', 'failed') AND updated_at < now() - make_interval(secs => ?)", [$idle]),
            'submission_attempt_mismatch' => DB::scalar(<<<'SQL'
                SELECT count(*) FROM submissions s JOIN submission_attempts a
                  ON a.submission_id = s.id AND a.attempt_no = s.current_attempt_no
                WHERE a.status <> s.status OR a.verdict IS DISTINCT FROM s.verdict
                SQL),
            'missing_current_attempt' => DB::scalar(<<<'SQL'
                SELECT count(*) FROM submissions s WHERE NOT EXISTS (
                  SELECT 1 FROM submission_attempts a WHERE a.submission_id = s.id AND a.attempt_no = s.current_attempt_no)
                SQL),
            'judged_without_tests' => DB::scalar(<<<'SQL'
                SELECT count(*) FROM submission_attempts a WHERE a.status = 'judged' AND a.verdict <> 'CE'
                  AND NOT EXISTS (SELECT 1 FROM submission_test_results t WHERE t.attempt_id = a.id)
                SQL),
            // Background attempts of an open rejudge must finish too (a cancelled rejudge may leave them behind).
            'rejudge_attempts_not_final' => DB::scalar(<<<'SQL'
                SELECT count(*) FROM submission_attempts a JOIN rejudge_batches b ON b.id = a.rejudge_batch_id
                WHERE b.status = 'running' AND a.status NOT IN ('judged', 'failed') AND a.created_at < now() - make_interval(secs => ?)
                SQL, [$idle]),
            'test_results_with_gaps' => DB::scalar(<<<'SQL'
                SELECT count(*) FROM (SELECT attempt_id FROM submission_test_results GROUP BY attempt_id
                  HAVING max(ordinal) <> count(*)) g
                SQL),
        ];
        $checks = array_map(fn (mixed $v): int => is_numeric($v) ? (int) $v : -1, $checks);
        $totals = array_map(fn (mixed $v): int => is_numeric($v) ? (int) $v : -1, [
            'submissions' => DB::scalar('SELECT count(*) FROM submissions'),
            'final' => DB::scalar("SELECT count(*) FROM submissions WHERE status IN ('judged', 'failed')"),
            'attempts' => DB::scalar('SELECT count(*) FROM submission_attempts'),
        ]);
        $ok = array_sum($checks) === 0;
        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $ok, 'checks' => $checks, 'totals' => $totals], JSON_THROW_ON_ERROR));
        } else {
            foreach ($checks + $totals as $k => $v) {
                $this->line(sprintf('%-28s %d', $k, $v));
            }
            $this->line($ok ? 'reconcile: ok' : 'reconcile: FAILED');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
