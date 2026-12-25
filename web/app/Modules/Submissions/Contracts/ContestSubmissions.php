<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

interface ContestSubmissions
{
    /**
     * Every submission of a contest with its current result: what a full recompute of the scoreboard reads.
     *
     * @return list<SubmissionFact>
     */
    public function facts(int $contestId): array;

    /**
     * The same, with the results of a rejudge in place of the current ones where they are final and not IE
     * (what the scoreboard would look like after applying it).
     *
     * @return list<SubmissionFact>
     */
    public function factsAfter(int $contestId, string $batchId): array;
}
