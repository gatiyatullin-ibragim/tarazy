<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = function (int $cap, array $bags): array {
        $best = array_fill(0, $cap + 1, 0);
        foreach ($bags as [$w, $c]) {
            for ($m = $cap; $m >= $w; $m--) {
                $best[$m] = max($best[$m], $best[$m - $w] + $c);
            }
        }
        $in = count($bags)." {$cap}\n".implode('', array_map(fn (array $b): string => "{$b[0]} {$b[1]}\n", $bags));

        return [$in, $best[$cap]."\n"];
    };
    $random = function (int $n, int $cap, int $maxW) use ($r): array {
        $bags = [];
        for ($i = 0; $i < $n; $i++) {
            $w = $r->getInt(1, $maxW);
            // Prices close to proportional to weight: greedy by ratio is tempting and often wrong.
            $bags[] = [$w, $w * 1000 + $r->getInt(0, 999)];
        }

        return [$cap, $bags];
    };
    $t = [$make(10, [[6, 30], [5, 20], [5, 20]]), $make(1, [[2, 5]]), $make(100000, [[100000, 1000000000]])];
    foreach ([[10, 50, 20], [100, 1000, 100], [100, 100000, 5000], [100, 99999, 100000], [100, 100000, 3000]] as [$n, $cap, $maxW]) {
        $t[] = $make(...$random($n, $cap, $maxW));
    }

    return $t;
};
