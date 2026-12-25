<?php

declare(strict_types=1);

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\ContestRefused;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Scoreboard\Services\Cells;
use App\Modules\Scoreboard\Services\Standings;
use App\Modules\Submissions\Contracts\ContestSubmissions;
use App\Modules\Submissions\Contracts\RejudgeRefused;
use App\Modules\Submissions\Contracts\Rejudges;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\ResultApplier;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Brief §7: "Инкрементальное обновление обязано совпадать с полным пересчётом; докажи property-тестом."
 *
 * Each seed plays a random contest: submissions at random times, results in random order, duplicates and stale
 * results, the freeze, an extension, rejudges applied or cancelled (with internal errors among their results).
 * After every event the cells kept incrementally must equal a recompute from the submissions, and the ranked
 * standings must equal the ones computed in memory from the same facts.
 */
const VERDICTS = ['OK', 'OK', 'WA', 'TLE', 'RE', 'CE', 'MLE', 'IE'];

/** A result with random per-test verdicts (IOI points depend on them). */
function randomResult(Randomizer $r, Submission $s, int $attemptNo): array
{
    $verdict = VERDICTS[$r->getInt(0, count(VERDICTS) - 1)];
    $result = judgeResult($s->public_id, $attemptNo, $verdict);
    if (! in_array($verdict, ['IE', 'CE'], true)) {
        foreach ($result['tests'] as $i => $t) {
            $result['tests'][$i]['verdict'] = $verdict === 'OK' ? 'OK' : ($r->getInt(0, 2) === 0 ? $verdict : 'OK');
        }
    }
    if ($verdict === 'CE') {
        $result['tests'] = [];
    }

    return $result;
}

function assertIncrementalEqualsRecompute(Contest $c, string $event): void
{
    $incremental = cellsOf($c);
    app(Cells::class)->recompute($c->id);
    expect(cellsOf($c))->toBe($incremental, "cells differ after {$event}");

    $info = app(ContestDirectory::class)->info($c->id);
    $fromCells = array_map(fn (array $r) => [$r['uid'], $r['rank'], $r['solved'], $r['penalty'], $r['score']], app(Standings::class)->board($info, 'jury')['rows']);
    $fromFacts = array_map(fn (array $r) => [$r['uid'], $r['rank'], $r['solved'], $r['penalty'], $r['score']], app(Standings::class)->fromFacts($info, app(ContestSubmissions::class)->facts($c->id)));
    expect($fromCells)->toBe($fromFacts, "standings differ after {$event}");
}

it('keeps the incremental scoreboard equal to a full recompute', function (int $seed): void {
    flushStreams();
    $r = new Randomizer(new Mt19937($seed));
    Carbon::setTestNow('2026-12-25 09:00:00');
    $owner = userWith(Role::Teacher);
    $people = [userWith(), userWith(), userWith(), userWith()];
    $problems = [judgeableProblem(3, "p{$seed}a"), judgeableProblem(3, "p{$seed}b"), judgeableProblem(3, "p{$seed}c")];
    withSubtasks($problems[2], [[40, [1]], [60, [1, 2, 3]]]);
    $rules = $seed % 2 === 0 ? 'ioi' : 'icpc';
    $c = contestWith($owner, $problems, $people, $rules, -1, ['penalize_ce' => $r->getInt(0, 1) === 1]);
    $applier = app(ResultApplier::class);
    $admin = app(ContestAdmin::class);
    $rejudges = app(Rejudges::class);
    /** @var list<array{Submission, int}> $waiting */
    $waiting = [];
    /** @var list<array> $applied */
    $applied = [];

    for ($step = 0; $step < 45; $step++) {
        Carbon::setTestNow(now()->addSeconds($r->getInt(1, 200)));
        $roll = $r->getInt(0, 99);
        if ($roll < 35) {
            $who = $people[$r->getInt(0, 3)];
            $s = contestSubmit($who, $c->refresh(), ['A', 'B', 'C'][$r->getInt(0, 2)]);
            $waiting[] = [$s, 1];
            $event = 'submit';
        } elseif ($roll < 70 && $waiting !== []) {
            // Results arrive in any order.
            $i = $r->getInt(0, count($waiting) - 1);
            [$s, $no] = $waiting[$i];
            array_splice($waiting, $i, 1);
            $result = randomResult($r, $s, $no);
            $applier->apply($result);
            $applied[] = $result;
            $event = 'result';
        } elseif ($roll < 78 && $applied !== []) {
            // A redelivered or stale result changes nothing.
            $again = $applied[$r->getInt(0, count($applied) - 1)];
            $applier->apply($r->getInt(0, 1) === 0 ? $again : [...$again, 'attempt_no' => $again['attempt_no'] + 7]);
            $event = 'duplicate';
        } elseif ($roll < 83) {
            $c->refresh();
            try {
                $admin->freezeNow($owner, $c, null);
            } catch (ContestRefused $e) {
                expect($e->key)->toBe('contests.refused.already_frozen');
            }
            $event = 'freeze';
        } elseif ($roll < 87) {
            $c->refresh();
            $admin->update($owner, $c, [
                'title' => $c->title, 'rules' => $c->rules, 'starts_at' => $c->starts_at, 'ends_at' => $c->ends_at->addMinutes(30),
                'freeze_at' => $c->freeze_at, 'penalty_minutes' => $c->penalty_minutes, 'penalize_ce' => $c->penalize_ce,
            ], null);
            $event = 'extension';
        } else {
            $info = app(ContestDirectory::class)->info($c->id);
            $versions = [];
            foreach ($info->problems as $p) {
                $versions[$p->problemId] = $p->versionId;
            }
            try {
                $batch = $rejudges->start($owner, $c->id, $versions, null, null);
            } catch (RejudgeRefused) {
                $event = 'rejudge refused';
                assertIncrementalEqualsRecompute($c, $event);

                continue;
            }
            foreach (Attempt::query()->whereHas('submission', fn ($q) => $q->where('contest_id', $c->id))->whereNotNull('rejudge_batch_id')->where('status', 'queued')->get() as $a) {
                $applier->apply(randomResult($r, Submission::query()->findOrFail($a->submission_id), $a->attempt_no));
            }
            assertIncrementalEqualsRecompute($c, 'rejudge results (not applied yet)');
            if ($r->getInt(0, 3) > 0) {
                $rejudges->apply($owner, $c->id, $batch->id, null);
                $event = 'rejudge applied';
            } else {
                $rejudges->cancel($owner, $c->id, $batch->id, null);
                $event = 'rejudge cancelled';
            }
        }
        assertIncrementalEqualsRecompute($c, "step {$step}: {$event}");
    }
    Carbon::setTestNow();
})->with(range(1, 16));
