<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

/** What other modules (Submissions, later Contests) may ask about problems. */
interface ProblemCatalog
{
    /** Internal id of a published problem, or null. */
    public function publishedId(string $slug): ?int;

    public function judgingSpec(int $problemId): JudgingSpec;

    /**
     * Display data for lists of submissions.
     *
     * @param  list<int>  $problemIds
     * @return array<int, array{slug: string, title: string}>
     */
    public function summaries(array $problemIds): array;
}
