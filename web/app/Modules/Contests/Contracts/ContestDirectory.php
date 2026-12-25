<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface ContestDirectory
{
    public function info(int $contestId): ?ContestInfo;

    public function infoByPublicId(string $publicId): ?ContestInfo;

    /** The contest owner and administrators. */
    public function isJury(Authenticatable $user, int $contestId): bool;

    public function isParticipant(int $userId, int $contestId): bool;

    /** Participants and the jury may see a contest. */
    public function canView(Authenticatable $user, int $contestId): bool;

    /**
     * Whether the user may submit this problem now (server time, the participant's extra minutes included).
     *
     * @throws ContestClosed
     */
    public function entry(Authenticatable $user, string $contestPublicId, string $label): ContestEntry;

    /**
     * Titles and version numbers of the pinned problems, and whether a newer version is published.
     *
     * @return array<string, array{title: string, version: int, newer_version: bool}> label => details
     */
    public function problemDetails(ContestInfo $contest): array;

    /** @return array<int, array{name: string, email: string, extra_minutes: int}> user id => participant */
    public function participants(int $contestId): array;

    /**
     * Pins a contest problem to its problem's current published version (before a rejudge). Audited.
     *
     * @return bool whether the pin changed
     */
    public function repin(Authenticatable $actor, int $contestId, int $contestProblemId, ?string $ip): bool;
}
