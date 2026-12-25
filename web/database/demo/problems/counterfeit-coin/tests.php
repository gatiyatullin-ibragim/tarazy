<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $answer = function (int $n): int {
        $k = 0;
        for ($p = 1; $p < $n; $p *= 3) {
            $k++;
        }

        return $k;
    };
    $make = fn (array $ns): array => [count($ns)."\n".implode("\n", $ns)."\n", implode("\n", array_map($answer, $ns))."\n"];
    $powers = [];
    for ($p = 1, $i = 0; $i <= 37; $i++, $p *= 3) {
        array_push($powers, $p, $p + 1, max(1, $p - 1));
    }
    $t = [$make([1, 2, 3, 4, 9, 10]), $make([1]), $make($powers), $make([1_000_000_000_000_000_000])];
    foreach ([1000, 100000] as $q) {
        $ns = [];
        for ($i = 0; $i < $q; $i++) {
            $ns[] = $r->getInt(1, 10 ** $r->getInt(1, 18));
        }
        $t[] = $make($ns);
    }

    return $t;
};
