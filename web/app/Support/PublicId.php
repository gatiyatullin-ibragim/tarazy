<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Public identifiers: 128 random bits rendered as 26 Crockford base32 characters.
 * They reveal neither how many rows exist nor when a row was created (data-model.md).
 */
final class PublicId
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const PATTERN = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    public static function generate(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        // 128 bits padded on the left to 130 = 26 groups of 5 bits.
        $bits = str_pad($bits, 130, '0', STR_PAD_LEFT);

        $id = '';
        foreach (str_split($bits, 5) as $group) {
            $id .= self::ALPHABET[(int) bindec($group)];
        }

        return $id;
    }

    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }
}
