<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * PostgreSQL `integer[]` ⇄ list of ints.
 *
 * @implements CastsAttributes<list<int>, mixed>
 */
final class PgIntArray implements CastsAttributes
{
    /** @return list<int> */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value) || ! preg_match('/^\{(-?\d+(,-?\d+)*)?\}$/', $value)) {
            return [];
        }
        $inner = substr($value, 1, -1);

        return $inner === '' ? [] : array_map(intval(...), explode(',', $inner));
    }

    /** @return array<string, string> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("{$key} must be a list of integers");
        }
        $items = [];
        foreach ($value as $v) {
            if (! is_int($v)) {
                throw new InvalidArgumentException("{$key} must be a list of integers");
            }
            $items[] = (string) $v;
        }

        return [$key => '{'.implode(',', $items).'}'];
    }
}
