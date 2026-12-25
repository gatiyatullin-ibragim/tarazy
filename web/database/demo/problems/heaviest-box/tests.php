<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = function (array $m): array {
        $best = $m === [] ? 0 : max($m);
        $at = (int) array_search($best, $m, true);

        return [count($m)."\n".implode(' ', $m)."\n", ($at + 1)." {$best}\n"];
    };
    $t = [$make([4, 9, 2, 9]), $make([7]), $make([1, 1, 1]), $make([1000000000, 1, 1000000000])];
    foreach ([10, 1000, 100000] as $n) {
        $m = [];
        for ($i = 0; $i < $n; $i++) {
            $m[] = $r->getInt(1, 1_000_000_000);
        }
        $t[] = $make($m);
    }
    $m = [];
    for ($i = 0; $i < 100000; $i++) {
        $m[] = $r->getInt(1, 50);
    }
    $t[] = $make($m);

    return $t;
};
