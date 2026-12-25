<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Package;

use RuntimeException;

/** A package that cannot be imported. Messages are shown to the author as they are (English, technical). */
final class InvalidPackage extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode('; ', $problems));
    }

    public static function because(string $problem): self
    {
        return new self([$problem]);
    }
}
