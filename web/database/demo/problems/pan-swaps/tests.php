<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $count = function (array $a): int {
        // Merge sort, as in the reference solution.
        $c = 0;
        $sort = function (array $a) use (&$sort, &$c): array {
            $n = count($a);
            if ($n < 2) {
                return $a;
            }
            $left = $sort(array_slice($a, 0, intdiv($n, 2)));
            $right = $sort(array_slice($a, intdiv($n, 2)));
            $out = [];
            $i = $j = 0;
            $nl = count($left);
            $nr = count($right);
            while ($i < $nl && $j < $nr) {
                if ($right[$j] < $left[$i]) {
                    $c += $nl - $i;
                    $out[] = $right[$j++];
                } else {
                    $out[] = $left[$i++];
                }
            }
            while ($i < $nl) {
                $out[] = $left[$i++];
            }
            while ($j < $nr) {
                $out[] = $right[$j++];
            }

            return $out;
        };
        $sort($a);

        return $c;
    };
    $make = fn (array $a): array => [count($a)."\n".implode(' ', $a)."\n", $count($a)."\n"];
    $rand = function (int $n, int $max) use ($r): array {
        $a = [];
        for ($i = 0; $i < $n; $i++) {
            $a[] = $r->getInt(1, $max);
        }

        return $a;
    };
    // Subtask 1: tests 1-6 (n <= 2000). Subtask 2: everything.
    $t = [$make([3, 1, 2]), $make([5]), $make([2, 2, 1, 1]), $make($rand(2000, 1_000_000_000)), $make(range(2000, 1, -1)), $make($rand(2000, 3))];
    $t[] = $make($rand(200000, 1_000_000_000));
    $t[] = $make(range(200000, 1, -1));
    $t[] = $make(range(1, 200000));
    $t[] = $make($rand(200000, 2));
    $t[] = $make(array_merge(range(100000, 1, -1), range(200000, 100001, -1)));

    return $t;
};
