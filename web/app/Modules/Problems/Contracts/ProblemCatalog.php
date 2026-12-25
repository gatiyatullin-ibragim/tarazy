<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

interface ProblemCatalog
{
    /** Internal id of a published problem, or null. */
    public function publishedId(string $slug): ?int;

    /** The published version of a problem (what new submissions are judged against). */
    public function judgingSpec(int $problemId): JudgingSpec;

    /** Any version, published or draft (package checks judge drafts). */
    public function judgingSpecForVersion(int $versionId): JudgingSpec;

    /**
     * Display data for lists of submissions.
     *
     * @param  list<int>  $problemIds
     * @return array<int, array{slug: string, title: string}>
     */
    public function summaries(array $problemIds): array;
}
