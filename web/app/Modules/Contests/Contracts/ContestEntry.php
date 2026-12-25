<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

/** Permission to submit one contest problem now, with everything the submission must record. */
final readonly class ContestEntry
{
    /** @param 'verdict'|'points' $scoring */
    public function __construct(
        public int $contestId,
        public int $problemId,
        public int $versionId,
        public string $scoring,
    ) {}
}
