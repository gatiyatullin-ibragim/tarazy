<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Support\ObjectStore;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Original demo problems (brief §14: no copies from public archives). Phase 4 ships three, enough to
 * exercise every checker kind end to end; phase 5 brings the full set of twelve.
 * Tests are generated from a fixed seed, so every installation gets byte-identical files and hashes.
 */
final class DemoProblems
{
    public function __construct(private readonly ObjectStore $store) {}

    /** @return list<string> slugs created or updated */
    public function install(): array
    {
        $done = [];
        foreach ($this->definitions() as $def) {
            $tests = ($def['tests'])(new Randomizer(new Mt19937(crc32($def['slug']))));
            $stored = [];
            foreach ($tests as $i => [$input, $answer, $sample]) {
                $stored[] = [
                    'ordinal' => $i + 1,
                    'input_sha256' => $this->store->put($input),
                    'answer_sha256' => $this->store->put($answer),
                    'input_bytes' => strlen($input),
                    'answer_bytes' => strlen($answer),
                    'is_sample' => $sample,
                ];
            }
            DB::transaction(function () use ($def, $stored): void {
                $problem = Problem::query()->updateOrCreate(['slug' => $def['slug']], [
                    'title' => $def['title'],
                    'statement' => $def['statement'],
                    'cpu_ms' => 1000, 'wall_ms' => 3000, 'memory_kib' => 262144, 'output_kib' => 1024,
                    'checker' => $def['checker'],
                    'float_epsilon' => $def['checker'] === 'float' ? 1e-6 : null,
                    'is_published' => true,
                ]);
                ProblemTest::query()->where('problem_id', $problem->id)->delete();
                foreach ($stored as $row) {
                    ProblemTest::query()->create($row + ['problem_id' => $problem->id]);
                }
            });
            $done[] = $def['slug'];
        }

        return $done;
    }

    /**
     * @return list<array{slug: string, title: string, checker: string, statement: string,
     *     tests: callable(Randomizer): list<array{string, string, bool}>}>
     */
    private function definitions(): array
    {
        return [
            [
                'slug' => 'two-weights',
                'title' => 'Две гири',
                'checker' => 'tokens',
                'statement' => <<<'TXT'
                    На левой чаше весов лежат две гири: a граммов и b граммов. Гирю какой массы нужно положить на правую чашу, чтобы весы пришли в равновесие?

                    Входные данные
                    Одна строка: целые числа a и b (0 ≤ a, b ≤ 10^18).

                    Выходные данные
                    Одно целое число — масса гири в граммах.
                    TXT,
                'tests' => function (Randomizer $r): array {
                    $t = [["3 5\n", "8\n", true], ["0 0\n", "0\n", false], ["1000000000000000000 1000000000000000000\n", "2000000000000000000\n", false]];
                    for ($i = 0; $i < 7; $i++) {
                        $a = $r->getInt(0, 10 ** ($i * 2 + 4));
                        $b = $r->getInt(0, 10 ** ($i * 2 + 4));
                        $t[] = ["{$a} {$b}\n", ($a + $b)."\n", false];
                    }

                    return $t;
                },
            ],
            [
                'slug' => 'balance-point',
                'title' => 'Точка равновесия',
                'checker' => 'tokens',
                'statement' => <<<'TXT'
                    В ряд стоят n ящиков, масса i-го равна m_i. Ряд нужно разрезать на две непустые части: левую (ящики 1…k) и правую (ящики k+1…n) так, чтобы разница масс частей была как можно меньше. Если подходящих k несколько, выберите наименьшее.

                    Входные данные
                    В первой строке — целое n (2 ≤ n ≤ 200 000). Во второй — n целых чисел m_i (1 ≤ m_i ≤ 10^9).

                    Выходные данные
                    Одно число k.
                    TXT,
                'tests' => function (Randomizer $r): array {
                    $make = function (array $m): array {
                        $total = array_sum($m);
                        $left = 0;
                        $best = PHP_INT_MAX;
                        $k = 1;
                        for ($i = 0; $i < count($m) - 1; $i++) {
                            $left += $m[$i];
                            $diff = abs($total - 2 * $left);
                            if ($diff < $best) {
                                [$best, $k] = [$diff, $i + 1];
                            }
                        }

                        return [count($m)."\n".implode(' ', $m)."\n", "{$k}\n"];
                    };
                    $t = [[...$make([3, 1, 2, 2]), true], [...$make([5, 5]), false], [...$make([1, 1, 1, 1, 1, 1]), false]];
                    foreach ([10, 100, 1000, 50000, 200000, 200000] as $n) {
                        $m = [];
                        for ($i = 0; $i < $n; $i++) {
                            $m[] = $r->getInt(1, 1_000_000_000);
                        }
                        $t[] = [...$make($m), false];
                    }
                    $t[] = [...$make(array_fill(0, 200000, 1_000_000_000)), false];

                    return $t;
                },
            ],
            [
                'slug' => 'average-load',
                'title' => 'Средняя нагрузка',
                'checker' => 'float',
                'statement' => <<<'TXT'
                    За смену весы взвесили n грузов. Найдите среднюю массу груза.

                    Входные данные
                    В первой строке — целое n (1 ≤ n ≤ 100 000). Во второй — n целых масс a_i (0 ≤ a_i ≤ 10^6).

                    Выходные данные
                    Среднюю массу. Ответ принимается, если абсолютная или относительная ошибка не больше 10^-6.
                    TXT,
                'tests' => function (Randomizer $r): array {
                    $make = fn (array $a): array => [count($a)."\n".implode(' ', $a)."\n", sprintf("%.9f\n", array_sum($a) / count($a))];
                    $t = [[...$make([1, 2, 4]), true], [...$make([0]), false], [...$make([1000000, 1000000]), false]];
                    foreach ([10, 1000, 100000] as $n) {
                        $a = [];
                        for ($i = 0; $i < $n; $i++) {
                            $a[] = $r->getInt(0, 1_000_000);
                        }
                        $t[] = [...$make($a), false];
                    }

                    return $t;
                },
            ],
        ];
    }
}
