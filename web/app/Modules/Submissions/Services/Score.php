<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

/**
 * IOI points of one judged attempt (0–100). With subtasks, a subtask's points count when every one of its tests is
 * OK; without subtasks every test weighs the same (rounded down). A test that did not run counts as failed.
 */
final class Score
{
    /**
     * @param  array<int, string>  $verdictByOrdinal
     * @param  list<array{points: int, tests: list<int>}>  $subtasks
     */
    public static function of(string $verdict, array $verdictByOrdinal, int $totalTests, array $subtasks): int
    {
        if ($verdict === 'CE' || $verdict === 'IE' || $totalTests === 0) {
            return 0;
        }
        $ok = fn (int $ordinal): bool => ($verdictByOrdinal[$ordinal] ?? null) === 'OK';
        if ($subtasks === []) {
            $passed = count(array_filter(range(1, $totalTests), $ok));

            return intdiv(100 * $passed, $totalTests);
        }
        $points = 0;
        foreach ($subtasks as $s) {
            if ($s['tests'] !== [] && array_reduce($s['tests'], fn (bool $all, int $t): bool => $all && $ok($t), true)) {
                $points += $s['points'];
            }
        }

        return min(100, $points);
    }
}
