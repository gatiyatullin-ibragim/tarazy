<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Rejudging with a preview (brief §7): new attempts are judged on the rejudge queue without touching the current
 * results; applying them is a separate, confirmed step. Only the jury reaches this (the caller checks).
 */
interface Rejudges
{
    /**
     * Starts rejudging the final submissions of a contest, optionally of some problems only, against the versions
     * now pinned by the contest.
     *
     * @param  array<int, int>  $versionByProblem  problem id => version to judge against (the contest's pins)
     * @param  list<int>|null  $problemIds  null: every problem
     *
     * @throws RejudgeRefused
     */
    public function start(Authenticatable $actor, int $contestId, array $versionByProblem, ?array $problemIds, ?string $ip): RejudgeBatch;

    /** The running rejudge of a contest, or the latest one. */
    public function latest(int $contestId): ?RejudgeBatch;

    /**
     * Makes the rejudged results current (all items must be final). IE items keep their old result.
     *
     * @throws RejudgeRefused
     */
    public function apply(Authenticatable $actor, int $contestId, string $batchId, ?string $ip): RejudgeBatch;

    /** @throws RejudgeRefused */
    public function cancel(Authenticatable $actor, int $contestId, string $batchId, ?string $ip): void;
}
