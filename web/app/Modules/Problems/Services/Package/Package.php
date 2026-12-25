<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Package;

/** A parsed, consistent problem package (docs/product/problem-format.md). */
final readonly class Package
{
    /**
     * @param  list<string>  $topics
     * @param  array{kind: string, float_epsilon: float|null, language: string|null, source: string|null}  $checker
     * @param  array{language: string, source: string}  $validator
     * @param  list<array{input: string, answer: string, sample: bool}>  $tests
     * @param  list<array{title: string, points: int, tests: list<int>}>  $subtasks
     * @param  list<array{name: string, language: string, source: string, expected: string}>  $solutions
     */
    public function __construct(
        public string $slug,
        public string $title,
        public array $topics,
        public int $difficulty,
        public string $statement,
        public int $cpuMs,
        public int $wallMs,
        public int $memoryKib,
        public int $outputKib,
        public array $checker,
        public array $validator,
        public array $tests,
        public array $subtasks,
        public array $solutions,
    ) {}
}
