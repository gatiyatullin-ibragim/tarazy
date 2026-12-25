<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Services;

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Contracts\ContestInfo;
use App\Modules\Contests\Contracts\ContestObserver;
use App\Modules\Submissions\Contracts\ContestSubmissions;
use App\Modules\Submissions\Contracts\SubmissionFact;
use App\Modules\Submissions\Contracts\SubmissionObserver;
use App\Support\Num;
use Illuminate\Support\Facades\DB;

/**
 * Scoreboard cells (ADR-0007): one row per participant and problem holding the facts of that cell and the two
 * projections derived from them, `jury` (everything) and `public` (nothing at or after the freeze).
 *
 * Incremental: a submission event replaces one fact (keyed by submission id, so duplicates and reordering are
 * harmless) and re-derives that cell. Full: recompute() rebuilds every cell from the submissions. The property
 * test checks that both give the same cells.
 */
final class Cells implements ContestObserver, SubmissionObserver
{
    public function __construct(
        private readonly ContestDirectory $contests,
        private readonly ContestSubmissions $submissions,
        private readonly Live $live,
    ) {}

    public function submissionChanged(SubmissionFact $fact): void
    {
        $contest = $this->contests->info($fact->contestId);
        $problem = $contest?->problemFor($fact->problemId);
        if ($contest === null || $problem === null || ! $this->contests->isParticipant($fact->userId, $contest->id)) {
            return;
        }
        $key = ['contest_id' => $contest->id, 'user_id' => $fact->userId, 'contest_problem_id' => $problem->id];
        DB::table('scoreboard_cells')->insertOrIgnore([...$key, 'facts' => '{}', 'jury' => '{}', 'public' => '{}']);
        $row = DB::table('scoreboard_cells')->where($key)->lockForUpdate()->first(['facts']);
        $facts = self::decode($row?->facts);
        $facts[$fact->submissionId] = self::fact($contest, $fact);
        DB::table('scoreboard_cells')->where($key)->update(self::derived($contest, $facts));
        $this->bump($contest->id);
    }

    public function contestRejudged(int $contestId): void
    {
        $this->recompute($contestId);
    }

    public function contestChanged(int $contestId): void
    {
        $this->recompute($contestId);
    }

    /** Rebuilds every cell of a contest from its submissions. */
    public function recompute(int $contestId): void
    {
        $contest = $this->contests->info($contestId);
        if ($contest === null) {
            return;
        }
        DB::table('scoreboard_cells')->where('contest_id', $contestId)->delete();
        foreach (self::cellsFromFacts($contest, $this->submissions->facts($contestId), array_keys($this->contests->participants($contestId))) as [$userId, $problemId, $facts]) {
            DB::table('scoreboard_cells')->insert(['contest_id' => $contestId, 'user_id' => $userId, 'contest_problem_id' => $problemId, ...self::derived($contest, $facts)]);
        }
        $this->bump($contestId);
    }

    /**
     * Groups facts into cells: [user id, contest problem id, facts]. Facts of non-participants or of problems no
     * longer in the contest are dropped, exactly as the incremental path drops them.
     *
     * @param  list<SubmissionFact>  $facts
     * @param  list<int>  $participants
     * @return list<array{int, int, array<string, array{0: int, 1: string, 2: ?string, 3: ?int, 4: int}>}>
     */
    public static function cellsFromFacts(ContestInfo $contest, array $facts, array $participants): array
    {
        $in = array_flip($participants);
        $cells = [];
        foreach ($facts as $f) {
            $problem = $contest->problemFor($f->problemId);
            if ($problem === null || ! isset($in[$f->userId])) {
                continue;
            }
            $cells[$f->userId][$problem->id][$f->submissionId] = self::fact($contest, $f);
        }
        $out = [];
        foreach ($cells as $userId => $byProblem) {
            foreach ($byProblem as $problemId => $cellFacts) {
                $out[] = [$userId, $problemId, $cellFacts];
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: string, 2: ?string, 3: ?int, 4: int} */
    public static function fact(ContestInfo $contest, SubmissionFact $f): array
    {
        $t = max(0, $f->submittedAt->getTimestamp() - $contest->startsAt->getTimestamp());

        return [$t, $f->final ? 'final' : 'pending', $f->final ? $f->verdict : null, $f->final ? $f->score : null, $f->sequence];
    }

    /**
     * @param  array<string, array{0: int, 1: string, 2: ?string, 3: ?int, 4: int}>  $facts
     * @return array{facts: string, jury: string, public: string}
     */
    public static function derived(ContestInfo $c, array $facts): array
    {
        ksort($facts);

        return [
            'facts' => json_encode((object) $facts, JSON_THROW_ON_ERROR),
            'jury' => json_encode(Rules::cell($facts, $c->rules, $c->penaltyMinutes, $c->penalizeCe, null), JSON_THROW_ON_ERROR),
            'public' => json_encode(Rules::cell($facts, $c->rules, $c->penaltyMinutes, $c->penalizeCe, $c->freezeSecond()), JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, array{0: int, 1: string, 2: ?string, 3: ?int, 4: int}> */
    public static function decode(mixed $json): array
    {
        $raw = is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : [];
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $id => $f) {
            if (is_array($f) && count($f) === 5) {
                $out[(string) $id] = [Num::int($f[0]), $f[1] === 'final' ? 'final' : 'pending', is_string($f[2]) ? $f[2] : null, is_int($f[3]) ? $f[3] : null, Num::int($f[4])];
            }
        }

        return $out;
    }

    private function bump(int $contestId): void
    {
        DB::statement('INSERT INTO scoreboard_versions (contest_id, version) VALUES (?, 1)
            ON CONFLICT (contest_id) DO UPDATE SET version = scoreboard_versions.version + 1', [$contestId]);
        DB::afterCommit(fn () => $this->live->changed($contestId));
    }
}
