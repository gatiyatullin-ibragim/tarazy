<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Events;

use Illuminate\Broadcasting\PrivateChannel;

/** A judge-progress message, forwarded as is (stage, seq, test, tests_total). */
final readonly class SubmissionProgress implements LiveEvent
{
    /** @param array<string, mixed> $progress */
    public function __construct(public string $submissionId, public array $progress) {}

    public function channel(): PrivateChannel
    {
        return new PrivateChannel("submissions.{$this->submissionId}");
    }

    public function name(): string
    {
        return 'submission.progress';
    }

    public function payload(): array
    {
        return array_intersect_key($this->progress, array_flip(['attempt_no', 'seq', 'stage', 'test', 'tests_total']));
    }
}
