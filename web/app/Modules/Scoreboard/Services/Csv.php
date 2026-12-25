<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Services;

/**
 * CSV for spreadsheets, safe against formula injection (OWASP "CSV Injection"): a text cell that a spreadsheet
 * would treat as a formula (starting with = + - @, a tab or a carriage return) gets a leading apostrophe.
 * Numbers are written as numbers.
 */
final class Csv
{
    public static function cell(string|int|null $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }

    /** @param list<string|int|null> $cells */
    public static function row(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells))."\r\n";
    }
}
