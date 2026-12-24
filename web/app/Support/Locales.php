<?php

declare(strict_types=1);

namespace App\Support;

final class Locales
{
    /** @return list<string> */
    public static function supported(): array
    {
        /** @var list<string> $locales */
        $locales = config('app.supported_locales');

        return $locales;
    }

    public static function fallback(): string
    {
        return config()->string('app.fallback_locale');
    }
}
