<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = function (array $m): array {
        $total = array_sum($m);
        $left = 0;
        $best = PHP_INT_MAX;
        $k = 1;
        for ($i = 0; $i < count($m) - 1; $i++) {
            $left += $m[$i];
            $diff = abs($total - 2 * $left);
            if ($diff < $best) {
                [$best, $k] = [$diff, $i + 1];
            }
        }

        return [count($m)."\n".implode(' ', $m)."\n", "{$k}\n"];
    };
    $t = [$make([3, 1, 2, 2]), $make([5, 5]), $make([1, 1, 1, 1, 1, 1]), $make([1, 1000000000])];
    foreach ([10, 100, 1000, 50000, 200000, 200000] as $n) {
        $m = [];
        for ($i = 0; $i < $n; $i++) {
            $m[] = $r->getInt(1, 1_000_000_000);
        }
        $t[] = $make($m);
    }
    $t[] = $make(array_fill(0, 200000, 1_000_000_000));

    return $t;
};
