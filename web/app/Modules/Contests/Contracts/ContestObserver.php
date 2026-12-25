<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

/**
 * Told (inside the same transaction) that a contest's schedule, freeze, problems or participants changed. The
 * scoreboard implements it; Contests does not depend on the scoreboard.
 */
interface ContestObserver
{
    public const CONTEST_OBSERVERS = 'contests.observers';

    public function contestChanged(int $contestId): void;
}
