<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

enum ApplyOutcome: string
{
    /** First result for the current attempt: stored. */
    case Applied = 'applied';
    /** The attempt is already final: a re-run or a re-delivered result. */
    case Duplicate = 'duplicate';
    /** For an attempt that is no longer current (rejudged meanwhile): fencing. */
    case Stale = 'stale';
    /** No such submission or attempt. */
    case Unknown = 'unknown';
}
