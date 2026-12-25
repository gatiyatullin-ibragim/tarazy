<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Contracts\Verdict;
use App\Modules\Submissions\Events\SubmissionUpdated;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\Rejudge;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Models\TestResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies judge results at most once per (submission, attempt), and only for the current attempt
 * (docs/architecture/submission-flow.md, "fencing"). Messages are schema-checked before they get here.
 */
final class ResultApplier
{
    public function __construct(
        private readonly Broadcaster $broadcaster,
        private readonly PackageChecks $checks,
        private readonly ProblemCatalog $problems,
        private readonly Observers $observers,
    ) {}

    /**
     * @param  array{submission_id: string, attempt_no: int, status: string, verdict: string, compile_log?: string,
     *     internal_error?: string, worker_id: string, finished_at: string,
     *     tests: list<array{ordinal: int, verdict: string, cpu_ms: int, wall_ms: int, memory_kib: int,
     *     exit_code?: int|null, signal?: int|null, reruns?: int}>}  $r
     */
    public function apply(array $r): ApplyOutcome
    {
        $outcome = DB::transaction(function () use ($r): ApplyOutcome {
            $s = Submission::query()->where('public_id', $r['submission_id'])->lockForUpdate()->first();
            if ($s === null) {
                return ApplyOutcome::Unknown;
            }
            $a = Attempt::query()->where('submission_id', $s->id)->where('attempt_no', $r['attempt_no'])->lockForUpdate()->first();
            // A rejudge attempt is newer than the current one and stays in the background until the rejudge is
            // applied; any other attempt but the current one is stale (fencing).
            $shadow = $a !== null && $a->rejudge_batch_id !== null && $r['attempt_no'] > $s->current_attempt_no;
            if ($r['attempt_no'] !== $s->current_attempt_no && ! $shadow) {
                return ApplyOutcome::Stale;
            }
            if ($a === null) {
                return ApplyOutcome::Unknown;
            }
            if ($shadow && Rejudge::query()->whereKey($a->rejudge_batch_id)->value('status') !== 'running') {
                return ApplyOutcome::Stale;
            }
            if ($a->status->isFinal()) {
                return ApplyOutcome::Duplicate;
            }
            $status = SubmissionStatus::from($r['status']);
            $verdict = Verdict::from($r['verdict']);
            $byOrdinal = [];
            foreach ($r['tests'] as $t) {
                $byOrdinal[$t['ordinal']] = $t['verdict'];
                TestResult::query()->insert([
                    'attempt_id' => $a->id,
                    'ordinal' => $t['ordinal'],
                    'verdict' => $t['verdict'],
                    'cpu_ms' => $t['cpu_ms'],
                    'wall_ms' => $t['wall_ms'],
                    'memory_kib' => $t['memory_kib'],
                    'exit_code' => $t['exit_code'] ?? null,
                    'signal' => $t['signal'] ?? null,
                    'reruns' => $t['reruns'] ?? 0,
                ]);
            }
            $score = null;
            if ($s->scoring === 'points' && $verdict !== Verdict::IE) {
                $spec = $this->problems->judgingSpecForVersion($a->problem_version_id ?? $s->problem_version_id);
                $score = Score::of($verdict->value, $byOrdinal, count($spec->tests), $spec->subtasks);
            }
            $finished = Carbon::parse($r['finished_at']);
            $a->forceFill([
                'status' => $status,
                'verdict' => $verdict,
                'score' => $score,
                'compile_log' => ($r['compile_log'] ?? '') === '' ? null : $r['compile_log'],
                'internal_error' => ($r['internal_error'] ?? '') === '' ? null : $r['internal_error'],
                'worker_id' => $r['worker_id'],
                'started_at' => $a->started_at ?? $finished,
                'finished_at' => $finished,
            ])->save();
            if ($shadow) {
                return ApplyOutcome::Applied;
            }
            $s->forceFill(['status' => $status, 'verdict' => $verdict, 'score' => $score])->save();
            if ($s->package_check_id !== null) {
                $this->checks->settle($s->package_check_id);
            }
            $this->observers->changed($s);
            DB::afterCommit(fn () => $this->broadcaster->send(new SubmissionUpdated($s->public_id, $status->value, $verdict->value)));

            return ApplyOutcome::Applied;
        });

        return $outcome;
    }

    /**
     * A progress event: moves the current attempt forward (queued → compiling → running) and forwards the
     * event to the browser. Never decides a verdict; stale or late events are dropped.
     *
     * @param  array{submission_id: string, attempt_no: int, stage: string, seq: int, tests_total?: int,
     *     test?: array{ordinal: int, verdict: string, cpu_ms: int, wall_ms: int, memory_kib: int}}  $p
     */
    public function progress(array $p): bool
    {
        $stage = match ($p['stage']) {
            'compiling' => SubmissionStatus::Compiling,
            'running' => SubmissionStatus::Running,
            default => null,
        };
        $forward = DB::transaction(function () use ($p, $stage): ?bool {
            $s = Submission::query()->where('public_id', $p['submission_id'])->lockForUpdate()->first();
            if ($s === null || $s->current_attempt_no !== $p['attempt_no'] || $s->status->isFinal()) {
                return null;
            }
            if ($stage === null || $stage === $s->status || ! $s->status->canBecome($stage)) {
                return false;
            }
            Attempt::query()->where('submission_id', $s->id)->where('attempt_no', $p['attempt_no'])
                ->update(['status' => $stage->value, 'started_at' => DB::raw('COALESCE(started_at, now())')]);
            $s->forceFill(['status' => $stage])->save();

            return true;
        });
        if ($forward === null) {
            return false;
        }
        $this->broadcaster->progress($p);

        return true;
    }
}
