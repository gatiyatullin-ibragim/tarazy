<?php

declare(strict_types=1);

use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Models\TestResult;
use App\Modules\Submissions\Services\ApplyOutcome;
use App\Modules\Submissions\Services\ResultApplier;
use App\Modules\Submissions\Services\SubmissionIntake;
use App\Support\MessageValidator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    flushStreams();
    $this->problem = judgeableProblem();
    $this->user = userWith();
    [$this->submission] = app(SubmissionIntake::class)->submit($this->user->id, $this->problem->id, 'python3', "print(1)\n", (string) Str::uuid());
    $this->applier = app(ResultApplier::class);
});

/** What a rejudge will do (phase 5): a new current attempt, the submission back in the queue. */
function rejudge(Submission $s): int
{
    $next = $s->refresh()->current_attempt_no + 1;
    DB::transaction(function () use ($s, $next): void {
        Attempt::query()->create(['submission_id' => $s->id, 'attempt_no' => $next, 'priority' => 'rejudge', 'status' => SubmissionStatus::Queued]);
        $s->forceFill(['current_attempt_no' => $next, 'status' => SubmissionStatus::Queued, 'verdict' => null])->save();
    });

    return $next;
}

it('applies the result of the current attempt once', function (): void {
    $r = judgeResult($this->submission->public_id, 1, 'WA');
    expect(app(MessageValidator::class)->check('judge-result', json_decode((string) json_encode($r))))->toBeNull();

    expect($this->applier->apply($r))->toBe(ApplyOutcome::Applied);
    $s = $this->submission->refresh();
    expect($s->status->value)->toBe('judged')->and($s->verdict?->value)->toBe('WA');
    $a = Attempt::query()->where('submission_id', $s->id)->sole();
    expect($a->worker_id)->toBe('test/slot-0')->and($a->finished_at)->not->toBeNull();
    expect(TestResult::query()->where('attempt_id', $a->id)->orderBy('ordinal')->pluck('verdict')->all())->toBe(['OK', 'OK', 'WA']);
});

it('ignores a redelivered result, even with a different verdict', function (): void {
    $this->applier->apply(judgeResult($this->submission->public_id, 1, 'OK'));
    expect($this->applier->apply(judgeResult($this->submission->public_id, 1, 'TLE')))->toBe(ApplyOutcome::Duplicate);
    expect($this->submission->refresh()->verdict?->value)->toBe('OK');
    expect(TestResult::query()->count())->toBe(3);
});

it('fences off results of an attempt that is no longer current', function (): void {
    rejudge($this->submission);
    expect($this->applier->apply(judgeResult($this->submission->public_id, 1, 'OK')))->toBe(ApplyOutcome::Stale);
    expect($this->submission->refresh()->status->value)->toBe('queued');
    expect($this->applier->apply(judgeResult($this->submission->public_id, 2, 'RE')))->toBe(ApplyOutcome::Applied);
    expect($this->submission->refresh()->verdict?->value)->toBe('RE');
});

it('reports results for unknown submissions without touching anything', function (): void {
    expect($this->applier->apply(judgeResult('0000000000000000000000000Z', 1)))->toBe(ApplyOutcome::Unknown);
    expect($this->applier->apply(judgeResult($this->submission->public_id, 7)))->toBe(ApplyOutcome::Stale);
});

it('stores an internal error (dead letter) as failed / IE, without tests', function (): void {
    $r = judgeResult($this->submission->public_id, 1, 'IE', override: ['internal_error' => 'job delivered 4 times without a result; moved to jobs.dead']);
    expect($this->applier->apply($r))->toBe(ApplyOutcome::Applied);
    $s = $this->submission->refresh();
    expect($s->status->value)->toBe('failed')->and($s->verdict?->value)->toBe('IE');
    expect(Attempt::query()->sole()->internal_error)->toContain('jobs.dead');
});

it('moves status forward on progress and never back', function (): void {
    $p = fn (string $stage, int $seq) => ['schema' => 'tarazy.judge-progress/1', 'submission_id' => $this->submission->public_id, 'attempt_no' => 1, 'stage' => $stage, 'seq' => $seq];

    expect($this->applier->progress($p('running', 3)))->toBeTrue();
    expect($this->submission->refresh()->status->value)->toBe('running');
    // A late "compiling" event (lossy, unordered) must not move it back.
    $this->applier->progress($p('compiling', 2));
    expect($this->submission->refresh()->status->value)->toBe('running');
    $this->applier->apply(judgeResult($this->submission->public_id, 1));
    expect($this->applier->progress($p('running', 9)))->toBeFalse();
    expect($this->submission->refresh()->status->value)->toBe('judged');
});

/*
 * Every (from, to) status pair, applied to an attempt directly in SQL: the database trigger and the enum agree,
 * and a final status never changes.
 */
dataset('status pairs', function (): array {
    $pairs = [];
    foreach (SubmissionStatus::cases() as $from) {
        foreach (SubmissionStatus::cases() as $to) {
            $pairs["{$from->value} -> {$to->value}"] = [$from, $to];
        }
    }

    return $pairs;
});

it('allows exactly the transitions the enum allows', function (SubmissionStatus $from, SubmissionStatus $to): void {
    $verdict = fn (SubmissionStatus $s) => match ($s) {
        SubmissionStatus::Judged => 'OK', SubmissionStatus::Failed => 'IE', default => null,
    };
    $id = DB::table('submission_attempts')->insertGetId([
        'submission_id' => $this->submission->id, 'attempt_no' => 2, 'priority' => 'practice',
        'status' => $from->value, 'verdict' => $verdict($from), 'finished_at' => $from->isFinal() ? now() : null, 'created_at' => now(),
    ]);
    // In a savepoint: a refused UPDATE must not abort the test's surrounding transaction.
    $update = fn () => DB::transaction(fn () => DB::table('submission_attempts')->where('id', $id)->update([
        'status' => $to->value, 'verdict' => $verdict($to), 'finished_at' => $to->isFinal() ? now() : null,
    ]));

    if ($from->canBecome($to)) {
        $update();
        expect(DB::table('submission_attempts')->where('id', $id)->value('status'))->toBe($to->value);
    } else {
        expect($update)->toThrow(QueryException::class, 'forbidden');
    }
    if ($from->isFinal()) {
        expect($from->canBecome($to))->toBe($from === $to);
    }
})->with('status pairs');

it('lets a submission return to the queue only with a new attempt', function (): void {
    $this->applier->apply(judgeResult($this->submission->public_id, 1));
    expect(fn () => DB::transaction(fn () => DB::table('submissions')->where('id', $this->submission->id)->update(['status' => 'queued', 'verdict' => null])))
        ->toThrow(QueryException::class, 'forbidden');
    rejudge($this->submission);
    expect($this->submission->refresh()->status->value)->toBe('queued');
});

/*
 * Property: any interleaving of progress, results, redeliveries and rejudges ends in the state of a simple
 * sequential model: the submission shows the first result that arrived for its current attempt, and every
 * attempt has at most one set of test results.
 */
it('matches a sequential model under random interleavings', function (int $seed): void {
    mt_srand($seed);
    $id = $this->submission->public_id;
    $current = 1;
    $model = [1 => null]; // attempt => verdict of its first applied result, null while open
    $verdicts = ['OK', 'WA', 'TLE', 'RE', 'IE'];
    $seq = 0;

    for ($step = 0; $step < 40; $step++) {
        $attempt = mt_rand(1, $current);
        switch (mt_rand(0, 9)) {
            case 0:
                if ($current < 4) {
                    $current = rejudge($this->submission);
                    $model[$current] = null;
                }
                break;
            case 1: case 2: case 3:
                $this->applier->progress(['schema' => 'tarazy.judge-progress/1', 'submission_id' => $id, 'attempt_no' => $attempt,
                    'stage' => ['compiling', 'running'][mt_rand(0, 1)], 'seq' => ++$seq]);
                break;
            default:
                $v = $verdicts[mt_rand(0, 4)];
                $outcome = $this->applier->apply(judgeResult($id, $attempt, $v));
                $expected = $attempt !== $current ? ApplyOutcome::Stale : ($model[$attempt] !== null ? ApplyOutcome::Duplicate : ApplyOutcome::Applied);
                expect($outcome)->toBe($expected);
                if ($expected === ApplyOutcome::Applied) {
                    $model[$attempt] = $v;
                }
        }
        $s = $this->submission->refresh();
        expect($s->current_attempt_no)->toBe($current)->and($s->verdict?->value)->toBe($model[$current]);
        if ($model[$current] !== null) {
            expect($s->status->value)->toBe($model[$current] === 'IE' ? 'failed' : 'judged');
        }
    }
    foreach (Attempt::query()->where('submission_id', $this->submission->id)->get() as $a) {
        expect($a->verdict?->value)->toBe($model[$a->attempt_no]);
        $rows = TestResult::query()->where('attempt_id', $a->id)->count();
        expect($rows)->toBe($model[$a->attempt_no] === null || $model[$a->attempt_no] === 'IE' ? 0 : 3);
    }
})->with(range(1, 30));
