<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Events;

use Illuminate\Broadcasting\PrivateChannel;

/** The submission reached a final state; the page reloads its data from the server. */
final readonly class SubmissionUpdated implements LiveEvent
{
    public function __construct(public string $submissionId, public string $status, public string $verdict) {}

    public function channel(): PrivateChannel
    {
        return new PrivateChannel("submissions.{$this->submissionId}");
    }

    public function name(): string
    {
        return 'submission.updated';
    }

    public function payload(): array
    {
        return ['status' => $this->status, 'verdict' => $this->verdict];
    }
}
