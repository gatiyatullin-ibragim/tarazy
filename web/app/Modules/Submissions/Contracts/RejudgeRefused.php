<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

use RuntimeException;

/** The message is a translation key. */
final class RejudgeRefused extends RuntimeException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct($key);
    }
}
