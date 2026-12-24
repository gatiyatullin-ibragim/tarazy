<?php

declare(strict_types=1);

namespace App\Modules\Audit\Contracts;

final readonly class AuditEntry
{
    /**
     * @param  'user'|'console'|'system'  $actorKind
     * @param  array<string, mixed>  $diff
     */
    public function __construct(
        public ?int $actorId,
        public string $actorKind,
        public string $action,
        public string $subjectType,
        public string $subjectId,
        public array $diff = [],
        public ?string $ip = null,
    ) {}
}
