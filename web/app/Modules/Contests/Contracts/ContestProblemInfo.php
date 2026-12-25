<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

final readonly class ContestProblemInfo
{
    public function __construct(
        public int $id,
        public string $label,
        public int $problemId,
        public int $versionId,
    ) {}
}
