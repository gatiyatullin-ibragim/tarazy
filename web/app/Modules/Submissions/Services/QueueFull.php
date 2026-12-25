<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use RuntimeException;

/** Backpressure: the judges are this far behind; the client is told to retry later. */
final class QueueFull extends RuntimeException
{
    public function __construct(public readonly int $lag)
    {
        parent::__construct("judge queue lag {$lag}");
    }
}
