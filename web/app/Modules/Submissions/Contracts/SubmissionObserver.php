<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

/**
 * Told, inside the same transaction, that a contest submission was accepted or got its final result. The
 * scoreboard implements it (Submissions does not depend on the scoreboard).
 */
interface SubmissionObserver
{
    public const SUBMISSION_OBSERVERS = 'submissions.observers';

    public function submissionChanged(SubmissionFact $fact): void;

    /** Many submissions changed at once (an applied rejudge): recompute the contest. */
    public function contestRejudged(int $contestId): void;
}
