<?php

declare(strict_types=1);

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use Illuminate\Support\Facades\DB;

final class DatabaseAuditLog implements AuditLog
{
    public function record(AuditEntry $entry): void
    {
        DB::table('audit_log')->insert([
            'actor_id' => $entry->actorId,
            'actor_kind' => $entry->actorKind,
            'action' => $entry->action,
            'subject_type' => $entry->subjectType,
            'subject_id' => $entry->subjectId,
            'diff' => json_encode($entry->diff, JSON_THROW_ON_ERROR),
            'ip' => $entry->ip,
        ]);
    }
}
