<?php

declare(strict_types=1);

use Random\Randomizer;

return function (Randomizer $r): array {
    // A mobile is three flat arrays indexed by node (1-based): weight or 0 for a rod, and a rod's two children.
    // Flat int arrays keep the 200 000-node tests within the test suite's memory limit.
    // Builds a random mobile: start with one weight, repeatedly turn a shallow weight into a rod with two weights.
    $build = function (int $n, int $maxW) use ($r): array {
        $w = [1 => $r->getInt(1, $maxW)];
        $left = [1 => 0];
        $right = [1 => 0];
        $depth = [1 => 0];
        $leaves = [1];
        $count = 1;
        while ($count + 2 <= $n && $leaves !== []) {
            $at = $r->getInt(0, count($leaves) - 1);
            $v = $leaves[$at];
            if ($depth[$v] >= 30) {
                array_splice($leaves, $at, 1);

                continue;
            }
            $a = $count + 1;
            $b = $a + 1;
            $count += 2;
            $w[$v] = 0;
            $left[$v] = $a;
            $right[$v] = $b;
            $w[$a] = $r->getInt(1, $maxW);
            $w[$b] = $r->getInt(1, $maxW);
            $left[$a] = $right[$a] = $left[$b] = $right[$b] = 0;
            $depth[$a] = $depth[$b] = $depth[$v] + 1;
            $leaves[$at] = $a;
            $leaves[] = $b;
        }

        return [$w, $left, $right];
    };
    // From the readable form used for hand-written tests: [1 => ['S', 2, 3], 2 => ['G', 5], ...].
    $flat = function (array $nodes): array {
        $w = $left = $right = [];
        foreach ($nodes as $i => $node) {
            $w[$i] = $node[0] === 'G' ? $node[1] : 0;
            $left[$i] = $node[0] === 'S' ? $node[1] : 0;
            $right[$i] = $node[0] === 'S' ? $node[2] : 0;
        }

        return [$w, $left, $right];
    };
    $make = function (array $mobile): array {
        [$w, $left, $right] = $mobile;
        $n = count($w);
        $order = [];
        $stack = [1];
        while ($stack !== []) {
            $v = array_pop($stack);
            $order[] = $v;
            if ($w[$v] === 0) {
                $stack[] = $left[$v];
                $stack[] = $right[$v];
            }
        }
        $need = [];
        for ($k = count($order) - 1; $k >= 0; $k--) {
            $v = $order[$k];
            $need[$v] = $w[$v] !== 0 ? $w[$v] : 2 * max($need[$left[$v]], $need[$right[$v]]);
        }
        $lines = [(string) $n];
        for ($i = 1; $i <= $n; $i++) {
            $lines[] = $w[$i] !== 0 ? "G {$w[$i]}" : "S {$left[$i]} {$right[$i]}";
        }

        return [implode("\n", $lines)."\n", $need[1]."\n"];
    };
    $sample = [1 => ['S', 2, 3], 2 => ['G', 3], 3 => ['S', 4, 5], 4 => ['G', 1], 5 => ['G', 2]];
    $t = [$make($flat($sample)), $make($flat([1 => ['G', 7]])), $make($flat([1 => ['S', 2, 3], 2 => ['G', 5], 3 => ['G', 5]]))];
    // A deep chain: 30 rods, each holding a weight and the next rod.
    $chain = [];
    for ($i = 0; $i < 30; $i++) {
        $chain[2 * $i + 1] = ['S', 2 * $i + 2, 2 * $i + 3];
        $chain[2 * $i + 2] = ['G', 1_000_000_000];
    }
    $chain[61] = ['G', 1_000_000_000];
    $t[] = $make($flat($chain));
    foreach ([[11, 10], [1001, 1000], [199999, 1_000_000_000], [200000, 1_000_000_000]] as [$n, $w]) {
        $t[] = $make($build($n, $w));
    }

    return $t;
};
