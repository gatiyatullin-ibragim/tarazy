<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    /**
     * Builds one test while answering it with a Fenwick tree, as the reference solution does. Operations are
     * produced one at a time by $next (kind, u, v) so that large tests never sit in memory as arrays.
     *
     * @param  list<int>  $a
     * @param  Closure(int): array{int, int, int}  $next
     */
    $make = function (array $a, int $q, Closure $next): array {
        $n = count($a);
        $fen = array_fill(0, $n + 1, 0);
        $cur = [0];
        for ($i = 1; $i <= $n; $i++) {
            $cur[$i] = $a[$i - 1];
            for ($j = $i; $j <= $n; $j += $j & -$j) {
                $fen[$j] += $a[$i - 1];
            }
        }
        $prefix = function (int $i) use (&$fen): int {
            $s = 0;
            for (; $i > 0; $i -= $i & -$i) {
                $s += $fen[$i];
            }

            return $s;
        };
        $in = "{$n} {$q}\n".implode(' ', $a)."\n";
        $out = '';
        for ($k = 0; $k < $q; $k++) {
            [$kind, $u, $v] = $next($k);
            $in .= "{$kind} {$u} {$v}\n";
            if ($kind === 1) {
                $d = $v - $cur[$u];
                $cur[$u] = $v;
                for ($j = $u; $j <= $n; $j += $j & -$j) {
                    $fen[$j] += $d;
                }
            } else {
                $out .= ($prefix($v) - $prefix($u - 1))."\n";
            }
        }

        return [$in, $out];
    };
    $masses = function (int $n) use ($r): array {
        $a = [];
        for ($i = 0; $i < $n; $i++) {
            $a[] = $r->getInt(0, 1_000_000_000);
        }

        return $a;
    };
    // Random operations; the last one is always a query. Wide queries cover almost the whole range.
    $random = fn (int $n, int $q, bool $wide): Closure => function (int $k) use ($r, $n, $q, $wide): array {
        if ($k === $q - 1 || $r->getInt(0, 1) === 1) {
            $l = $wide ? $r->getInt(1, min(10, $n)) : $r->getInt(1, $n);

            return [2, $l, $wide ? $r->getInt(max($l, $n - 10), $n) : $r->getInt($l, $n)];
        }

        return [1, $r->getInt(1, $n), $r->getInt(0, 1_000_000_000)];
    };
    $sample = [[2, 1, 4], [1, 2, 10], [2, 2, 3], [2, 4, 4]];
    $t = [$make([5, 1, 3, 2], 4, fn (int $k): array => $sample[$k]), $make([0], 1, fn (): array => [2, 1, 1])];
    $t[] = $make($masses(1000), 1000, $random(1000, 1000, false));
    $t[] = $make($masses(1000), 1000, $random(1000, 1000, true));
    $t[] = $make(array_fill(0, 1000, 1_000_000_000), 1000, fn (): array => [2, 1, 1000]);
    $t[] = $make($masses(200000), 200000, $random(200000, 200000, false));
    $t[] = $make($masses(200000), 200000, $random(200000, 200000, true));
    $t[] = $make(array_fill(0, 200000, 1_000_000_000), 200000, fn (): array => [2, 1, 200000]);
    $t[] = $make($masses(200000), 200000, $random(200000, 200000, true));

    return $t;
};
