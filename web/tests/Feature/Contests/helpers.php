<?php

declare(strict_types=1);

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Models\ContestParticipant;
use App\Modules\Contests\Models\ContestProblem;
use App\Modules\Identity\Models\User;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemSubtask;
use App\Modules\Scoreboard\Services\Cells;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\SubmissionIntake;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A contest built directly in the database (the admin service refuses a start in the past), already started
 * unless $startsInMinutes > 0.
 *
 * @param  list<Problem>  $problems
 * @param  list<User>  $participants
 * @param  array<string, mixed>  $override
 */
function contestWith(User $owner, array $problems, array $participants, string $rules = 'icpc', int $startsInMinutes = -10, array $override = []): Contest
{
    $c = Contest::query()->create([
        'title' => 'Тестовый контест', 'owner_id' => $owner->id, 'rules' => $rules,
        'starts_at' => now()->addMinutes($startsInMinutes)->startOfSecond(), 'ends_at' => now()->addMinutes($startsInMinutes + 300)->startOfSecond(),
        'penalty_minutes' => 20, 'penalize_ce' => false, ...$override,
    ]);
    foreach ($problems as $i => $p) {
        ContestProblem::query()->create(['contest_id' => $c->id, 'label' => chr(ord('A') + $i), 'problem_id' => $p->id, 'problem_version_id' => $p->published_version_id]);
    }
    foreach ($participants as $u) {
        ContestParticipant::query()->insert(['contest_id' => $c->id, 'user_id' => $u->id]);
    }
    app(Cells::class)->recompute($c->id);

    return $c->refresh();
}

function contestSubmit(User $user, Contest $c, string $label, string $source = "print(1)\n"): Submission
{
    $entry = app(ContestDirectory::class)->entry($user, $c->public_id, $label);
    [$s] = app(SubmissionIntake::class)->submit($user->id, $entry->problemId, 'python3', $source.Str::random(8), (string) Str::uuid(), entry: $entry);

    return $s->refresh();
}

/** Subtasks for an already published version (written past the immutability trigger, as test setup only). */
function withSubtasks(Problem $p, array $subtasks): void
{
    DB::statement('ALTER TABLE problem_subtasks DISABLE TRIGGER problem_subtasks_frozen');
    foreach ($subtasks as $i => [$points, $tests]) {
        ProblemSubtask::query()->create(['version_id' => $p->published_version_id, 'number' => $i + 1, 'title' => "s{$i}", 'points' => $points, 'tests' => $tests]);
    }
    DB::statement('ALTER TABLE problem_subtasks ENABLE TRIGGER problem_subtasks_frozen');
}

/** @return array<string, array{jury: mixed, public: mixed, facts: mixed}> every cell of a contest, comparable */
function cellsOf(Contest $c): array
{
    $out = [];
    foreach (DB::table('scoreboard_cells')->where('contest_id', $c->id)->orderBy('user_id')->orderBy('contest_problem_id')->get() as $r) {
        $out["{$r->user_id}/{$r->contest_problem_id}"] = [
            'jury' => json_decode((string) $r->jury, true),
            'public' => json_decode((string) $r->public, true),
            'facts' => json_decode((string) $r->facts, true),
        ];
    }

    return $out;
}
