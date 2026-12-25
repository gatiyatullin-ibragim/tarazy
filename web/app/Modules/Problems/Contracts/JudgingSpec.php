<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

/** Everything judging needs to know about a problem, as published to judge-job messages. */
final readonly class JudgingSpec
{
    /**
     * @param  array{kind: string, float_epsilon?: float}  $checker
     * @param  list<array{ordinal: int, input_sha256: string, answer_sha256: string}>  $tests
     */
    public function __construct(
        public int $problemId,
        public int $cpuMs,
        public int $wallMs,
        public int $memoryKib,
        public int $outputKib,
        public array $checker,
        public array $tests,
    ) {}
}
