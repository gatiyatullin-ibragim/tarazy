<?php

declare(strict_types=1);

namespace App\Modules\Contests\Services;

use RuntimeException;

/** A teacher action that the contest's state does not allow; the message is a translation key. */
final class ContestRefused extends RuntimeException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct($key);
    }
}
