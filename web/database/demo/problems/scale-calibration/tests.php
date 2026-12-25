<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    $make = function (array $p): array {
        $n = count($p);
        [$sx, $sy, $sxx, $sxy] = [0, 0, 0, 0];
        foreach ($p as [$x, $y]) {
            $sx += $x;
            $sy += $y;
            $sxx += $x * $x;
            $sxy += $x * $y;
        }
        // Exact rational a = num/den with integers (fit in 64 bits for these limits); b from it.
        $num = $n * $sxy - $sx * $sy;
        $den = $n * $sxx - $sx * $sx;
        $a = bcdiv((string) $num, (string) $den, 20);
        $b = bcdiv(bcsub((string) $sy, bcmul($a, (string) $sx, 20), 20), (string) $n, 20);

        return [
            $n."\n".implode('', array_map(fn (array $q): string => "{$q[0]} {$q[1]}\n", $p)),
            sprintf("%.10f %.10f\n", (float) $a, (float) $b),
        ];
    };
    $line = function (int $n, float $a, float $b, int $noise) use ($r): array {
        $p = [];
        for ($i = 0; $i < $n; $i++) {
            $x = $r->getInt(1, 10000);
            $y = (int) round($a * $x + $b) + $r->getInt(-$noise, $noise);
            $p[] = [$x, max(0, min(20000, $y))];
        }
        $p[0][0] = 1;
        $p[1][0] = 10000;

        return $p;
    };
    $t = [$make([[1, 3], [2, 5], [3, 7], [4, 10]]), $make([[1, 0], [2, 0]]), $make([[10000, 20000], [1, 0]])];
    foreach ([[10, 1.02, 5.0, 3], [1000, 0.98, -2.0, 10], [100000, 1.5, 17.0, 50], [100000, 1.0, 0.0, 0]] as [$n, $a, $b, $noise]) {
        $t[] = $make($line($n, $a, $b, $noise));
    }

    return $t;
};
