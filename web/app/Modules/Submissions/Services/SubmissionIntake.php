<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Contests\Contracts\ContestEntry;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Submission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Accepts a submission exactly once per (user, Idempotency-Key): the submission, its first attempt and the
 * outbox row for the job are one transaction (ADR-0005). A retry with the same key and body returns the
 * same submission; the same key with another body is a conflict.
 */
final class SubmissionIntake
{
    public function __construct(
        private readonly ProblemCatalog $problems,
        private readonly Streams $streams,
        private readonly Observers $observers,
    ) {}

    public static function requestHash(int $problemId, string $language, string $source, ?int $contestId = null): string
    {
        // Practice hashes keep their phase 4 shape, so stored keys stay valid.
        $parts = $contestId === null ? [$problemId, $language, $source] : [$problemId, $language, $source, $contestId];

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /**
     * Refuses work when the judges are too far behind. Practice is refused first; contests have a much higher
     * limit (brief §5.3: "практика ограничивается раньше контеста").
     */
    public function assertCapacity(string $priority): void
    {
        $limit = match ($priority) {
            'practice' => config()->integer('judge.practice_max_lag'),
            'contest' => config()->integer('judge.contest_max_lag'),
            default => null,
        };
        if ($limit === null) {
            return;
        }
        $lag = $this->streams->jobLag();
        if ($lag > $limit) {
            throw new QueueFull($lag);
        }
    }

    /**
     * A practice submission (latest published version), or a contest one when $entry is given (the contest's pinned
     * version, contest priority, IOI points if the contest says so).
     *
     * @return array{Submission, bool} the submission and whether this call created it
     */
    public function submit(int $userId, int $problemId, string $language, string $source, string $idempotencyKey, string $priority = 'practice', ?ContestEntry $entry = null): array
    {
        $hash = self::requestHash($problemId, $language, $source, $entry?->contestId);
        $existing = $this->existing($userId, $idempotencyKey, $hash);
        if ($existing !== null) {
            return [$existing, false];
        }
        $spec = $entry === null ? $this->problems->judgingSpec($problemId) : $this->problems->judgingSpecForVersion($entry->versionId);
        $priority = $entry === null ? $priority : 'contest';
        try {
            $submission = DB::transaction(function () use ($userId, $problemId, $language, $source, $idempotencyKey, $hash, $priority, $spec, $entry): Submission {
                $s = Submission::query()->create([
                    'user_id' => $userId,
                    // Explicit: JobPayload reads it from the model, which does not know the column default.
                    'kind' => 'solution',
                    'problem_id' => $problemId,
                    'problem_version_id' => $spec->versionId,
                    'contest_id' => $entry?->contestId,
                    'scoring' => $entry === null ? 'verdict' : $entry->scoring,
                    'language' => $language,
                    'source' => $source,
                    'source_sha256' => hash('sha256', $source),
                    'status' => SubmissionStatus::Queued,
                    'current_attempt_no' => 1,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                ]);
                Attempt::query()->create([
                    'submission_id' => $s->id, 'attempt_no' => 1, 'priority' => $priority, 'status' => SubmissionStatus::Queued,
                ]);
                OutboxMessage::query()->create([
                    'stream' => Streams::JOBS[$priority],
                    'payload' => JobPayload::for($s, 1, $priority, $spec),
                ]);
                $this->observers->changed($s->refresh());

                return $s;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent request with the same key won the race: answer with its submission.
            $winner = $this->existing($userId, $idempotencyKey, $hash);
            if ($winner === null) {
                throw $e;
            }

            return [$winner, false];
        }

        return [$submission, true];
    }

    private function existing(int $userId, string $key, string $hash): ?Submission
    {
        $s = Submission::query()->where('user_id', $userId)->where('idempotency_key', $key)->first();
        if ($s !== null && ! hash_equals($s->request_hash, $hash)) {
            throw new IdempotencyConflict('Idempotency-Key reused with a different request');
        }

        return $s;
    }

    /** Position among queued submissions (1 = next), for the honest "you are N-th" message. */
    public function queuePosition(Submission $s): ?int
    {
        if ($s->status !== SubmissionStatus::Queued) {
            return null;
        }

        return Submission::query()->where('status', SubmissionStatus::Queued->value)->where('id', '<=', $s->id)->count();
    }
}
