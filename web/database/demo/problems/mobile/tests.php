<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    // Builds a random mobile: start with one weight, repeatedly turn a shallow weight into a rod with two weights.
    $build = function (int $n, int $maxW) use ($r): array {
        $nodes = [1 => ['G', $r->getInt(1, $maxW)]];
        $depth = [1 => 0];
        $leaves = [1];
        while (count($nodes) + 2 <= $n && $leaves !== []) {
            $at = $r->getInt(0, count($leaves) - 1);
            $v = $leaves[$at];
            if ($depth[$v] >= 30) {
                array_splice($leaves, $at, 1);

                continue;
            }
            $a = count($nodes) + 1;
            $b = $a + 1;
            $nodes[$v] = ['S', $a, $b];
            $nodes[$a] = ['G', $r->getInt(1, $maxW)];
            $nodes[$b] = ['G', $r->getInt(1, $maxW)];
            $depth[$a] = $depth[$b] = $depth[$v] + 1;
            $leaves[$at] = $a;
            $leaves[] = $b;
        }

        return $nodes;
    };
    $make = function (array $nodes): array {
        $need = [];
        $order = [];
        $stack = [1];
        while ($stack !== []) {
            $v = array_pop($stack);
            $order[] = $v;
            if ($nodes[$v][0] === 'S') {
                $stack[] = $nodes[$v][1];
                $stack[] = $nodes[$v][2];
            }
        }
        foreach (array_reverse($order) as $v) {
            $need[$v] = $nodes[$v][0] === 'G' ? $nodes[$v][1] : 2 * max($need[$nodes[$v][1]], $need[$nodes[$v][2]]);
        }
        $in = count($nodes)."\n";
        for ($i = 1; $i <= count($nodes); $i++) {
            $in .= implode(' ', $nodes[$i])."\n";
        }

        return [$in, $need[1]."\n"];
    };
    $sample = [1 => ['S', 2, 3], 2 => ['G', 3], 3 => ['S', 4, 5], 4 => ['G', 1], 5 => ['G', 2]];
    $t = [$make($sample), $make([1 => ['G', 7]]), $make([1 => ['S', 2, 3], 2 => ['G', 5], 3 => ['G', 5]])];
    // A deep chain: 30 rods, each holding a weight and the next rod.
    $chain = [];
    for ($i = 0; $i < 30; $i++) {
        $chain[2 * $i + 1] = ['S', 2 * $i + 2, 2 * $i + 3];
        $chain[2 * $i + 2] = ['G', 1_000_000_000];
    }
    $chain[61] = ['G', 1_000_000_000];
    $t[] = $make($chain);
    foreach ([[11, 10], [1001, 1000], [199999, 1_000_000_000], [200000, 1_000_000_000]] as [$n, $w]) {
        $t[] = $make($build($n, $w));
    }

    return $t;
};
