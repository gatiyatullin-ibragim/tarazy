<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

use Carbon\CarbonImmutable;

/** One contest submission as the scoreboard sees it: who, which problem, when, and its current outcome. */
final readonly class SubmissionFact
{
    public function __construct(
        public string $submissionId,
        public int $contestId,
        public int $userId,
        public int $problemId,
        public CarbonImmutable $submittedAt,
        public bool $final,
        public ?string $verdict,
        public ?int $score,
        /** Order of arrival (the internal submission id): breaks ties between submissions in the same second. Never shown. */
        public int $sequence,
    ) {}
}
