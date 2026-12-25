<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

/** Everything judging needs to know about one problem version, as published to judge-job messages. */
final readonly class JudgingSpec
{
    /**
     * @param  array{kind: string, float_epsilon?: float, language?: string, source_sha256?: string}  $checker
     * @param  list<array{ordinal: int, input_sha256: string, answer_sha256: string}>  $tests
     * @param  list<array{points: int, tests: list<int>}>  $subtasks  empty: every test weighs the same
     */
    public function __construct(
        public int $problemId,
        public int $versionId,
        public int $cpuMs,
        public int $wallMs,
        public int $memoryKib,
        public int $outputKib,
        public array $checker,
        public array $tests,
        public array $subtasks = [],
    ) {}
}
