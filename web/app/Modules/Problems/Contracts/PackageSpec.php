<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

/**
 * What a package check runs for one version: the test validator and every author solution with the verdict it must
 * get. `fingerprint` hashes everything judged; publishing requires a passed check with the same fingerprint.
 */
final readonly class PackageSpec
{
    /**
     * @param  array{language: string, source: string}|null  $validator
     * @param  list<array{name: string, language: string, source: string, expected: string}>  $solutions
     */
    public function __construct(
        public int $problemId,
        public int $versionId,
        public string $slug,
        public string $title,
        public string $fingerprint,
        public ?array $validator,
        public array $solutions,
    ) {}
}
