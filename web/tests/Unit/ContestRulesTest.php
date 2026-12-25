<?php

declare(strict_types=1);

use App\Modules\Scoreboard\Services\Csv;
use App\Modules\Scoreboard\Services\Rules;
use App\Modules\Submissions\Services\Score;

/** @param list<array{int, string, ?string, ?int}> $list */
function facts(array $list): array
{
    $out = [];
    foreach ($list as $i => $f) {
        // The fifth element is the order of arrival.
        $out[sprintf('S%02d', $i)] = [...$f, $i];
    }

    return $out;
}

it('counts ICPC penalty: minutes of the first OK plus 20 per earlier rejection', function (): void {
    $cell = Rules::cell(facts([[60, 'final', 'WA', null], [125, 'final', 'TLE', null], [3599, 'final', 'OK', null], [4000, 'final', 'WA', null]]), 'icpc', 20, false, null);
    expect($cell)->toMatchArray(['solved' => true, 'at' => 3599, 'tries' => 2, 'penalty' => 59 + 40, 'pending' => 0]);
});

it('does not count CE unless the contest says so, and never counts IE', function (): void {
    $f = facts([[10, 'final', 'CE', null], [20, 'final', 'IE', null], [120, 'final', 'OK', null]]);
    expect(Rules::cell($f, 'icpc', 20, false, null))->toMatchArray(['tries' => 0, 'penalty' => 2])
        ->and(Rules::cell($f, 'icpc', 20, true, null))->toMatchArray(['tries' => 1, 'penalty' => 22]);
});

it('orders facts by time, not by arrival', function (): void {
    $late = ['Z' => [100, 'final', 'WA', null, 1], 'A' => [200, 'final', 'OK', null, 2]];
    $early = ['A' => [200, 'final', 'OK', null, 2], 'Z' => [100, 'final', 'WA', null, 1]];
    expect(Rules::cell($late, 'icpc', 20, false, null))->toBe(Rules::cell($early, 'icpc', 20, false, null))
        ->and(Rules::cell($late, 'icpc', 20, false, null)['tries'])->toBe(1);
});

it('keeps the order of arrival for submissions in the same second, whatever their ids', function (): void {
    // Regression: ties were broken by the random public id, so an OK could count before the WA sent just before it.
    $waFirst = ['Z' => [1800, 'final', 'WA', null, 1], 'A' => [1800, 'final', 'OK', null, 2]];
    $okFirst = ['Z' => [1800, 'final', 'OK', null, 1], 'A' => [1800, 'final', 'WA', null, 2]];
    expect(Rules::cell($waFirst, 'icpc', 20, false, null))->toMatchArray(['tries' => 1, 'penalty' => 50])
        ->and(Rules::cell($okFirst, 'icpc', 20, false, null))->toMatchArray(['tries' => 0, 'penalty' => 30]);
});

it('shows pending submissions and hides everything from the freeze on', function (): void {
    $f = facts([[100, 'final', 'WA', null], [500, 'pending', null, null], [900, 'final', 'OK', null]]);
    expect(Rules::cell($f, 'icpc', 20, false, null))->toMatchArray(['solved' => true, 'tries' => 1, 'pending' => 1])
        // Frozen at 600 s: the OK at 900 s is not visible, only that something is pending.
        ->and(Rules::cell($f, 'icpc', 20, false, 600))->toMatchArray(['solved' => false, 'tries' => 1, 'pending' => 2]);
});

it('takes the best IOI score and ignores IE', function (): void {
    $f = facts([[10, 'final', 'WA', 40], [20, 'final', 'IE', null], [30, 'final', 'TLE', 70], [40, 'final', 'WA', 30]]);
    expect(Rules::cell($f, 'ioi', 20, false, null))->toMatchArray(['score' => 70, 'at' => 30, 'tries' => 3, 'solved' => false])
        ->and(Rules::cell($f, 'ioi', 20, false, 25))->toMatchArray(['score' => 40, 'pending' => 2]);
});

it('ranks with shared places on equal results', function (): void {
    $solved = fn (int $at, int $tries) => ['solved' => true, 'at' => $at, 'tries' => $tries, 'pending' => 0, 'penalty' => intdiv($at, 60) + 20 * $tries, 'score' => 100];
    $rows = Rules::rank([
        1 => ['A' => $solved(600, 0)],
        2 => ['A' => $solved(600, 0)],
        3 => ['A' => $solved(300, 1)],
        4 => [],
    ], [1 => 'Б', 2 => 'А', 3 => 'В', 4 => 'Г'], 'icpc');
    expect(array_map(fn ($r) => [$r['name'], $r['rank']], $rows))->toBe([['А', 1], ['Б', 1], ['В', 3], ['Г', 4]]);
});

it('scores IOI subtasks only when every test of a subtask passes', function (): void {
    $v = [1 => 'OK', 2 => 'OK', 3 => 'WA', 4 => 'OK'];
    expect(Score::of('WA', $v, 4, [['points' => 30, 'tests' => [1, 2]], ['points' => 70, 'tests' => [1, 3, 4]]]))->toBe(30)
        ->and(Score::of('WA', $v, 4, []))->toBe(75)
        ->and(Score::of('WA', [1 => 'OK'], 4, []))->toBe(25)
        ->and(Score::of('CE', [], 4, []))->toBe(0)
        ->and(Score::of('OK', [1 => 'OK', 2 => 'OK', 3 => 'OK'], 3, []))->toBe(100);
});

it('writes CSV cells a spreadsheet will not run as formulas', function (string $in, string $out): void {
    expect(Csv::cell($in))->toBe($out);
})->with([
    ['=HYPERLINK("http://x","y")', '"\'=HYPERLINK(""http://x"",""y"")"'],
    ['+1+1', '"\'+1+1"'],
    ['-2', '"\'-2"'],
    ['@SUM(A1)', '"\'@SUM(A1)"'],
    ["\tTAB", "\"'\tTAB\""],
    ['Демо-студент 01', '"Демо-студент 01"'],
]);
