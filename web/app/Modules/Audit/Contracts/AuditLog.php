<?php

declare(strict_types=1);

namespace App\Modules\Audit\Contracts;

/** Append-only journal of teacher and administrator actions (brief §9). Every module writes through this. */
interface AuditLog
{
    public function record(AuditEntry $entry): void;
}
