<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What judging needs from problem authoring: the package to check, the reasons a version cannot be published yet,
 * and publication itself. Publication is offered here so that only the package-check flow (Submissions) calls it.
 */
interface ProblemAuthoring
{
    /** The author of the problem or an administrator. */
    public function canManage(Authenticatable $user, int $problemId): bool;

    /** The current draft of a problem, by slug: [problem id, version id], or null if there is no draft. */
    /** @return array{0: int, 1: int}|null */
    public function draftOf(string $slug): ?array;

    /** The version a check would run on: the draft if there is one, else the published version. */
    public function currentVersionOf(string $slug): ?int;

    public function packageSpec(int $versionId): PackageSpec;

    /**
     * Static reasons the version cannot be published (empty list: none). Judged checks come on top.
     *
     * @return list<string> translation keys of the problems found
     */
    public function lint(int $versionId): array;

    /** Freezes the draft and makes it the problem's current version. */
    public function publish(int $versionId, int $userId, ?string $ip): void;
}
