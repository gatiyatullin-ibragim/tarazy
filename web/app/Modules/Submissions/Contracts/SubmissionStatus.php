<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

/**
 * Status of an attempt (and of a submission, which shows its current attempt). The same table is enforced
 * by the `submission_status_transition` trigger; tests check both with every pair.
 */
enum SubmissionStatus: string
{
    case Queued = 'queued';
    case Compiling = 'compiling';
    case Running = 'running';
    case Judged = 'judged';
    case Failed = 'failed';

    public function isFinal(): bool
    {
        return $this === self::Judged || $this === self::Failed;
    }

    private function rank(): ?int
    {
        return match ($this) {
            self::Queued => 0,
            self::Compiling => 1,
            self::Running => 2,
            default => null,
        };
    }

    /** Attempts move forward only (progress is lossy, so stages may be skipped); final is final. */
    public function canBecome(self $next): bool
    {
        if ($next === $this) {
            return true;
        }
        $from = $this->rank();
        $to = $next->rank();

        return $from !== null && ($to === null || $to > $from);
    }
}
