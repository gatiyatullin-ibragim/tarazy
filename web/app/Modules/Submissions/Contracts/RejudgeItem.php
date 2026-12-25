<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

use Carbon\CarbonImmutable;

final readonly class RejudgeItem
{
    public function __construct(
        public string $submissionId,
        public int $userId,
        public int $problemId,
        public CarbonImmutable $submittedAt,
        public ?string $oldVerdict,
        public ?int $oldScore,
        public bool $final,
        public ?string $newVerdict,
        public ?int $newScore,
    ) {}

    /** An internal error never replaces a result: applying keeps the old one. */
    public function changes(): bool
    {
        return $this->final && $this->newVerdict !== 'IE'
            && ($this->newVerdict !== $this->oldVerdict || $this->newScore !== $this->oldScore);
    }
}
