<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = function (array $m, int $k): array {
        $lo = $m === [] ? 0 : max($m);
        $hi = array_sum($m);
        $trucks = function (int $limit) use ($m): int {
            $used = 1;
            $load = 0;
            foreach ($m as $x) {
                if ($load + $x > $limit) {
                    $used++;
                    $load = 0;
                }
                $load += $x;
            }

            return $used;
        };
        while ($lo < $hi) {
            $mid = $lo + intdiv($hi - $lo, 2);
            if ($trucks($mid) <= $k) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return [count($m)." {$k}\n".implode(' ', $m)."\n", "{$lo}\n"];
    };
    $rand = function (int $n, int $max) use ($r): array {
        $m = [];
        for ($i = 0; $i < $n; $i++) {
            $m[] = $r->getInt(1, $max);
        }

        return $m;
    };
    $t = [$make([4, 3, 5, 1, 2], 2), $make([7], 1), $make([1, 1, 1], 3), $make([3, 3, 3], 2)];
    $t[] = $make($rand(100, 100), 7);
    $t[] = $make($rand(1000, 1_000_000_000), 999);
    $t[] = $make($rand(200000, 1_000_000_000), 1);
    $t[] = $make($rand(200000, 1_000_000_000), 200000);
    $t[] = $make($rand(200000, 1_000_000_000), 317);
    $t[] = $make($rand(200000, 1000), 50000);

    return $t;
};
