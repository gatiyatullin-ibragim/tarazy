<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $t = [[3, 5], [0, 0], [10 ** 18, 10 ** 18], [2147483647, 1], [1, 999999999999999999]];
    for ($i = 0; $i < 7; $i++) {
        $max = 10 ** ($i * 2 + 4);
        $t[] = [$r->getInt(0, $max), $r->getInt(0, $max)];
    }

    return array_map(fn (array $p): array => ["{$p[0]} {$p[1]}\n", bcadd((string) $p[0], (string) $p[1])."\n"], $t);
};
