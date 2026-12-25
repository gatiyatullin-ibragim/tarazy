<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * PostgreSQL `text[]` ⇄ list of strings (one-dimensional, no NULL elements: topics).
 *
 * @implements CastsAttributes<list<string>, mixed>
 */
final class PgTextArray implements CastsAttributes
{
    /** @return list<string> */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value) || strlen($value) < 2 || $value === '{}') {
            return [];
        }
        $inner = substr($value, 1, -1);
        $out = [];
        $item = '';
        $quoted = false;
        for ($i = 0, $n = strlen($inner); $i < $n; $i++) {
            $c = $inner[$i];
            if ($quoted && $c === '\\' && $i + 1 < $n) {
                $item .= $inner[++$i];
            } elseif ($c === '"') {
                $quoted = ! $quoted;
            } elseif ($c === ',' && ! $quoted) {
                $out[] = $item;
                $item = '';
            } else {
                $item .= $c;
            }
        }
        $out[] = $item;

        return $out;
    }

    /** @return array<string, string> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("{$key} must be a list of strings");
        }
        $items = [];
        foreach ($value as $v) {
            if (! is_string($v)) {
                throw new InvalidArgumentException("{$key} must be a list of strings");
            }
            $items[] = '"'.addcslashes($v, '"\\').'"';
        }

        return [$key => '{'.implode(',', $items).'}'];
    }
}
