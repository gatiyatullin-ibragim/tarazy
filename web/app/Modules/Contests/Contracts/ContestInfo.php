<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

use Carbon\CarbonImmutable;

/** A contest as other modules see it. Times are UTC; "seconds" in scoreboards count from startsAt. */
final readonly class ContestInfo
{
    /** @param list<ContestProblemInfo> $problems ordered by label */
    public function __construct(
        public int $id,
        public string $publicId,
        public string $title,
        public string $rules,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public ?CarbonImmutable $freezeAt,
        public ?CarbonImmutable $unfrozenAt,
        public int $penaltyMinutes,
        public bool $penalizeCe,
        public array $problems,
    ) {}

    public function isIoi(): bool
    {
        return $this->rules === 'ioi';
    }

    /** Seconds from the start after which results are hidden from everyone but the jury, or null. */
    public function freezeSecond(): ?int
    {
        if ($this->freezeAt === null || $this->unfrozenAt !== null) {
            return null;
        }

        return (int) $this->startsAt->diffInSeconds($this->freezeAt);
    }

    public function problem(int $contestProblemId): ?ContestProblemInfo
    {
        foreach ($this->problems as $p) {
            if ($p->id === $contestProblemId) {
                return $p;
            }
        }

        return null;
    }

    public function problemFor(int $problemId): ?ContestProblemInfo
    {
        foreach ($this->problems as $p) {
            if ($p->problemId === $problemId) {
                return $p;
            }
        }

        return null;
    }
}
