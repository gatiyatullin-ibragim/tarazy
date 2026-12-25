<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Submissions\Events\LiveEvent;
use App\Modules\Submissions\Events\SubmissionProgress;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\Broadcaster as Connection;
use Throwable;

/**
 * Live updates are a convenience: the database is the truth and the page reloads it. A broadcast failure
 * (Reverb down) is reported and never undoes or blocks applying a result.
 */
final class Broadcaster
{
    public function __construct(private readonly BroadcastManager $broadcast) {}

    public function send(LiveEvent $event): void
    {
        try {
            /** @var Connection $connection */
            $connection = $this->broadcast->connection();
            $connection->broadcast([$event->channel()], $event->name(), $event->payload());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param array<string, mixed> $progress */
    public function progress(array $progress): void
    {
        $id = $progress['submission_id'] ?? null;
        if (is_string($id)) {
            $this->send(new SubmissionProgress($id, $progress));
        }
    }
}
