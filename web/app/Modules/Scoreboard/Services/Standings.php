<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Services;

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Contracts\ContestInfo;
use App\Modules\Submissions\Contracts\SubmissionFact;
use App\Support\Num;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reading the scoreboard. Every reader (page, API, CSV, live updates) goes through forViewer(), which picks the
 * audience: the jury reads `jury` cells; everyone else reads `public` cells, which never contain a result submitted
 * at or after the freeze. A participant additionally gets their own row from the jury cells ("me"), never anyone
 * else's.
 */
final class Standings
{
    public function __construct(private readonly ContestDirectory $contests) {}

    /**
     * @return array{contest: array{id: string, title: string, rules: string, frozen: bool, starts_at: string, ends_at: string},
     *     problems: list<array{label: string, title: string}>, rows: list<array<string, mixed>>, me: array<string, mixed>|null,
     *     audience: string, version: int}
     */
    public function forViewer(ContestInfo $contest, Authenticatable $viewer): array
    {
        $jury = $this->contests->isJury($viewer, $contest->id);
        $board = $this->board($contest, $jury ? 'jury' : 'public');
        $uid = $viewer->getAuthIdentifier();
        $me = null;
        if (! $jury && is_int($uid) && $this->contests->isParticipant($uid, $contest->id)) {
            $own = Rules::rank([$uid => $this->cells($contest, 'jury', $uid)[$uid] ?? []], [$uid => ''], $contest->rules)[0];
            $me = self::present($contest, $own);
            unset($me['rank'], $me['name']);
        }
        $rows = array_map(fn (array $r): array => ['me' => $r['uid'] === $uid, ...self::present($contest, $r)], $board['rows']);

        return [...$board, 'rows' => $rows, 'me' => $me, 'audience' => $jury ? 'jury' : 'public'];
    }

    /**
     * The ranked rows of one audience, cached per scoreboard version.
     *
     * @param  'jury'|'public'  $audience
     * @return array{contest: array{id: string, title: string, rules: string, frozen: bool, starts_at: string, ends_at: string},
     *     problems: list<array{label: string, title: string}>, rows: list<array{uid: int, rank: int, name: string, solved: int,
     *     penalty: int, score: int, last: ?int, cells: array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>}>,
     *     version: int}
     */
    public function board(ContestInfo $contest, string $audience): array
    {
        $version = Num::int(DB::table('scoreboard_versions')->where('contest_id', $contest->id)->value('version'));
        $frozen = $contest->freezeAt !== null && $contest->unfrozenAt === null && now()->greaterThanOrEqualTo($contest->freezeAt);
        // The freeze state is part of the key: the projection changes when the freeze time passes.
        $key = "scoreboard:{$contest->id}:{$version}:{$audience}:".($frozen ? 'f' : 'l').':'.$contest->endsAt->getTimestamp();

        return Cache::remember($key, 600, function () use ($contest, $audience, $version, $frozen): array {
            $names = array_map(fn (array $p): string => $p['name'], $this->contests->participants($contest->id));

            return [
                'contest' => self::header($contest, $frozen && $audience === 'public'),
                'problems' => $this->problemList($contest),
                'rows' => Rules::rank($this->cells($contest, $audience), $names, $contest->rules),
                'version' => $version,
            ];
        });
    }

    /**
     * Standings computed from facts in memory (rejudge preview: before and after), jury audience.
     *
     * @param  list<SubmissionFact>  $facts
     * @return list<array{uid: int, rank: int, name: string, solved: int, penalty: int, score: int, last: ?int, cells: array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>}>
     */
    public function fromFacts(ContestInfo $contest, array $facts): array
    {
        $names = array_map(fn (array $p): string => $p['name'], $this->contests->participants($contest->id));
        $labels = [];
        foreach ($contest->problems as $p) {
            $labels[$p->id] = $p->label;
        }
        $byUser = [];
        foreach (Cells::cellsFromFacts($contest, $facts, array_keys($names)) as [$userId, $problemId, $cellFacts]) {
            $byUser[$userId][$labels[$problemId]] = Rules::cell($cellFacts, $contest->rules, $contest->penaltyMinutes, $contest->penalizeCe, null);
        }

        return Rules::rank($byUser, $names, $contest->rules);
    }

    /**
     * @param  'jury'|'public'  $audience
     * @return array<int, array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>>
     */
    private function cells(ContestInfo $contest, string $audience, ?int $onlyUser = null): array
    {
        $labels = [];
        foreach ($contest->problems as $p) {
            $labels[$p->id] = $p->label;
        }
        $q = DB::table('scoreboard_cells')->where('contest_id', $contest->id);
        if ($onlyUser !== null) {
            $q->where('user_id', $onlyUser);
        }
        $out = [];
        foreach ($q->get(['user_id', 'contest_problem_id', $audience === 'jury' ? 'jury as cell' : 'public as cell']) as $r) {
            $label = $labels[(int) $r->contest_problem_id] ?? null;
            $cell = json_decode((string) $r->cell, true, flags: JSON_THROW_ON_ERROR);
            if ($label !== null && is_array($cell)) {
                $out[Num::int($r->user_id)][$label] = [
                    'solved' => (bool) ($cell['solved'] ?? false),
                    'at' => isset($cell['at']) && is_int($cell['at']) ? $cell['at'] : null,
                    'tries' => Num::int($cell['tries'] ?? 0),
                    'pending' => Num::int($cell['pending'] ?? 0),
                    'penalty' => Num::int($cell['penalty'] ?? 0),
                    'score' => Num::int($cell['score'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /** @return list<array{label: string, title: string}> */
    private function problemList(ContestInfo $contest): array
    {
        $details = $this->contests->problemDetails($contest);

        return array_map(fn ($p): array => ['label' => $p->label, 'title' => $details[$p->label]['title'] ?? $p->label], $contest->problems);
    }

    /** @return array{id: string, title: string, rules: string, frozen: bool, starts_at: string, ends_at: string} */
    private static function header(ContestInfo $c, bool $frozen): array
    {
        return [
            'id' => $c->publicId,
            'title' => $c->title,
            'rules' => $c->rules,
            'frozen' => $frozen,
            'starts_at' => $c->startsAt->toIso8601String(),
            'ends_at' => $c->endsAt->toIso8601String(),
        ];
    }

    /**
     * What leaves the server for one row: no internal user id; per cell only what the rules display.
     *
     * @param  array{uid: int, rank: int, name: string, solved: int, penalty: int, score: int, last: ?int, cells: array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>}  $r
     * @return array<string, mixed>
     */
    public static function present(ContestInfo $c, array $r): array
    {
        $cells = [];
        foreach ($r['cells'] as $label => $cell) {
            $cells[$label] = $c->isIoi()
                ? ['score' => $cell['score'], 'tried' => $cell['tries'] > 0, 'pending' => $cell['pending']]
                : ['solved' => $cell['solved'], 'minute' => $cell['at'] === null || ! $cell['solved'] ? null : intdiv($cell['at'], 60), 'tries' => $cell['tries'], 'pending' => $cell['pending']];
        }

        return $c->isIoi()
            ? ['rank' => $r['rank'], 'name' => $r['name'], 'score' => $r['score'], 'cells' => $cells]
            : ['rank' => $r['rank'], 'name' => $r['name'], 'solved' => $r['solved'], 'penalty' => $r['penalty'], 'cells' => $cells];
    }
}
