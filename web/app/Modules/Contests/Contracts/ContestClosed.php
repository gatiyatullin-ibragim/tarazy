<?php

declare(strict_types=1);

namespace App\Modules\Contests\Contracts;

use RuntimeException;

/** Submitting is not possible: unknown contest or problem, not a participant, not started yet, or over. */
final class ContestClosed extends RuntimeException
{
    /** @param 'not_found'|'not_started'|'ended' $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct("contest closed: {$reason}");
    }
}
