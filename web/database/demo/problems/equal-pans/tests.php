<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    // The answer file holds the jury's YES/NO and one split; the checker accepts any valid split.
    $make = function (array $w): array {
        $total = array_sum($w);
        $in = count($w)."\n".implode(' ', $w)."\n";
        if ($total % 2 !== 0) {
            return [$in, "NO\n"];
        }
        $half = intdiv($total, 2);
        $from = [0 => -1];
        foreach ($w as $i => $x) {
            foreach (array_keys($from) as $s) {
                $t = $s + $x;
                if ($t <= $half && ! isset($from[$t])) {
                    $from[$t] = $i;
                }
            }
        }
        if (! isset($from[$half])) {
            return [$in, "NO\n"];
        }
        // $from[$t] = index of the weight that first reached $t, from a sum reached by earlier weights only.
        $left = [];
        for ($s = $half; $s > 0; $s -= $w[$from[$s]]) {
            $left[] = $from[$s] + 1;
        }

        return [$in, "YES\n".count($left)."\n".implode(' ', $left)."\n"];
    };
    $rand = function (int $n, int $max) use ($r): array {
        $w = [];
        for ($i = 0; $i < $n; $i++) {
            $w[] = $r->getInt(1, $max);
        }

        return $w;
    };
    $even = function (int $n, int $max) use ($rand, $r): array {
        $w = $rand($n, $max);
        if (array_sum($w) % 2 !== 0) {
            $w[$r->getInt(0, $n - 1)] += $w[0] < $max ? 1 : -1;
        }

        return $w;
    };
    // Subtask 1: tests 1-7 (n <= 18).
    $t = [
        $make([3, 1, 1, 2, 2, 1]),
        $make([2, 3]),
        $make([5]),
        $make([3, 3, 2, 2, 2]),
        $make($even(18, 1000)),
        $make($even(18, 20)),
        $make(array_merge(array_fill(0, 17, 2), [1000])),
    ];
    $t[] = $make($even(100, 1000));
    $t[] = $make($even(100, 1000));
    $t[] = $make($even(100, 3));
    $t[] = $make(array_fill(0, 100, 1000));
    $t[] = $make(array_merge(array_fill(0, 99, 2), [998]));
    $t[] = $make(array_merge([1000, 999], array_fill(0, 98, 1)));
    $t[] = $make($rand(100, 1000));

    return $t;
};
