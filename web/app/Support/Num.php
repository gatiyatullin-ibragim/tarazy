<?php

declare(strict_types=1);

namespace App\Support;

/** Numbers read from the database (pluck, value, aggregates and jsonb) arrive as mixed. */
final class Num
{
    public static function int(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }
}
