<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

use Carbon\CarbonImmutable;

final readonly class RejudgeBatch
{
    /**
     * @param  'running'|'applied'|'cancelled'  $status
     * @param  list<RejudgeItem>  $items
     */
    public function __construct(
        public string $id,
        public int $contestId,
        public string $status,
        public CarbonImmutable $createdAt,
        public array $items,
    ) {}

    public function finished(): int
    {
        return count(array_filter($this->items, fn (RejudgeItem $i): bool => $i->final));
    }

    public function ready(): bool
    {
        return $this->finished() === count($this->items);
    }
}
