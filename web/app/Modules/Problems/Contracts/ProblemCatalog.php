<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

interface ProblemCatalog
{
    /**
     * Internal id of a published problem, or null. By default only problems listed in the catalogue (practice);
     * contests also reach unlisted ones.
     */
    public function publishedId(string $slug, bool $listedOnly = true): ?int;

    /**
     * What a participant reads: title, sanitised statement, limits and the sample tests of one version.
     *
     * @return array{slug: string, title: string, version: int, statement_html: string, cpu_ms: int, memory_kib: int,
     *     checker: string, samples: list<array{ordinal: int, input: string, answer: string}>}
     */
    public function statement(int $versionId): array;

    /**
     * @param  list<int>  $versionIds
     * @return array<int, array{slug: string, title: string, version: int, listed: bool}>
     */
    public function versionSummaries(array $versionIds): array;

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
