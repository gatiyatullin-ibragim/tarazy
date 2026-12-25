<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Services;

/**
 * Contest rules as pure functions (brief §7). A cell is derived from the facts of one participant on one problem;
 * the same function serves incremental updates and full recomputes, which the property test compares.
 *
 * A fact is [seconds from the start, 'pending'|'final', verdict|null, score|null, submission sequence], keyed by
 * submission id. Facts are ordered by time and then by the sequence (the order of arrival): two submissions in the
 * same second keep their real order, whatever their random public ids.
 *
 * ICPC: solved at the first OK; every earlier rejected submission costs `penalty` minutes. CE costs only if the
 * contest says so; IE never costs (brief §5.3) and is ignored. Nothing after the first OK counts.
 * IOI: the best score of all submissions.
 * Hidden facts (at or after the freeze, for everyone but the jury) show only as "pending".
 */
final class Rules
{
    /**
     * @param  array<string, array{0: int, 1: string, 2: ?string, 3: ?int, 4: int}>  $facts
     * @return array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}
     */
    public static function cell(array $facts, string $rules, int $penaltyMinutes, bool $penalizeCe, ?int $hideFrom): array
    {
        uksort($facts, fn (string $a, string $b): int => [$facts[$a][0], $facts[$a][4]] <=> [$facts[$b][0], $facts[$b][4]]);
        $cell = ['solved' => false, 'at' => null, 'tries' => 0, 'pending' => 0, 'penalty' => 0, 'score' => 0];
        if ($rules === 'ioi') {
            $best = null;
            foreach ($facts as [$t, $state, $verdict, $score]) {
                if (($hideFrom !== null && $t >= $hideFrom) || $state !== 'final') {
                    $cell['pending']++;

                    continue;
                }
                if ($verdict === 'IE') {
                    continue;
                }
                $cell['tries']++;
                if ($best === null || ($score ?? 0) > $best) {
                    $best = $score ?? 0;
                    $cell['at'] = $t;
                }
            }
            $cell['score'] = $best ?? 0;
            $cell['solved'] = $cell['score'] === 100;

            return $cell;
        }
        foreach ($facts as [$t, $state, $verdict]) {
            if (($hideFrom !== null && $t >= $hideFrom) || $state !== 'final') {
                $cell['pending']++;

                continue;
            }
            if ($verdict === 'OK') {
                $cell['solved'] = true;
                $cell['at'] = $t;
                $cell['penalty'] = intdiv($t, 60) + $cell['tries'] * $penaltyMinutes;
                // A submission still pending before the OK may yet cost a try; anything after the OK never counts.
                break;
            }
            if ($verdict === 'IE' || ($verdict === 'CE' && ! $penalizeCe)) {
                continue;
            }
            $cell['tries']++;
        }
        if ($cell['solved']) {
            $cell['score'] = 100;
        }

        return $cell;
    }

    /**
     * Totals and places. Ties share a place: ICPC compares solved, penalty and the time of the last solve; IOI the
     * total score.
     *
     * @param  array<int, array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>>  $cellsByUser
     * @param  array<int, string>  $names  every participant, user id => name
     * @return list<array{uid: int, rank: int, name: string, solved: int, penalty: int, score: int, last: ?int,
     *     cells: array<string, array{solved: bool, at: ?int, tries: int, pending: int, penalty: int, score: int}>}>
     */
    public static function rank(array $cellsByUser, array $names, string $rules): array
    {
        $rows = [];
        foreach ($names as $uid => $name) {
            $cells = $cellsByUser[$uid] ?? [];
            $solved = 0;
            $penalty = 0;
            $score = 0;
            $last = null;
            foreach ($cells as $c) {
                $score += $c['score'];
                if ($c['solved'] && $rules === 'icpc') {
                    $solved++;
                    $penalty += $c['penalty'];
                    $last = max($last ?? 0, $c['at'] ?? 0);
                }
            }
            $rows[] = ['uid' => $uid, 'rank' => 0, 'name' => $name, 'solved' => $solved, 'penalty' => $penalty, 'score' => $score, 'last' => $last, 'cells' => $cells];
        }
        $key = fn (array $r): array => $rules === 'ioi' ? [-$r['score']] : [-$r['solved'], $r['penalty'], $r['last'] ?? 0];
        usort($rows, fn (array $a, array $b): int => [$key($a), $a['name'], $a['uid']] <=> [$key($b), $b['name'], $b['uid']]);
        foreach ($rows as $i => &$r) {
            $r['rank'] = $i > 0 && $key($rows[$i - 1]) === $key($r) ? $rows[$i - 1]['rank'] : $i + 1;
        }
        unset($r);

        return $rows;
    }
}
