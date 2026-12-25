<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = fn (array $a): array => [count($a)."\n".implode(' ', $a)."\n", sprintf("%.9f\n", array_sum($a) / count($a))];
    $t = [$make([1, 2, 4]), $make([0]), $make([1000000, 1000000]), $make([1, 2])];
    foreach ([10, 1000, 100000] as $n) {
        $a = [];
        for ($i = 0; $i < $n; $i++) {
            $a[] = $r->getInt(0, 1_000_000);
        }
        $t[] = $make($a);
    }

    return $t;
};
