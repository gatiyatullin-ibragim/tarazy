<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Contracts\ContestSubmissions;
use App\Modules\Submissions\Contracts\RejudgeBatch;
use App\Modules\Submissions\Contracts\RejudgeItem;
use App\Modules\Submissions\Contracts\RejudgeRefused;
use App\Modules\Submissions\Contracts\Rejudges;
use App\Modules\Submissions\Contracts\SubmissionFact;
use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Rejudge;
use App\Modules\Submissions\Models\Submission;
use App\Support\Num;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Contest submissions for the scoreboard, and rejudges with a preview (ADR-0014).
 *
 * A rejudge adds attempt N+1 to every chosen submission with rejudge_batch_id set. The submission keeps pointing at
 * its current attempt, so its verdict, the participant's page and the scoreboard do not move. ResultApplier stores
 * the new results on the background attempts only. Applying switches current_attempt_no to them in one transaction
 * (an IE result is never applied) and the scoreboard recomputes the contest.
 */
final class ContestJudging implements ContestSubmissions, Rejudges
{
    public const MAX_ITEMS = 5000;

    public function __construct(
        private readonly ProblemCatalog $problems,
        private readonly Observers $observers,
        private readonly AuditLog $audit,
    ) {}

    public function facts(int $contestId): array
    {
        $out = [];
        foreach (Submission::query()->where('contest_id', $contestId)->orderBy('id')->cursor() as $s) {
            $fact = Observers::fact($s);
            if ($fact !== null) {
                $out[] = $fact;
            }
        }

        return $out;
    }

    public function factsAfter(int $contestId, string $batchId): array
    {
        $batch = Rejudge::query()->where('contest_id', $contestId)->where('public_id', $batchId)->first();
        if ($batch === null) {
            return $this->facts($contestId);
        }
        $replacements = [];
        foreach ($this->items($batch) as $item) {
            if ($item->changes()) {
                $replacements[$item->submissionId] = $item;
            }
        }

        return array_map(function (SubmissionFact $f) use ($replacements): SubmissionFact {
            $r = $replacements[$f->submissionId] ?? null;

            return $r === null ? $f : new SubmissionFact($f->submissionId, $f->contestId, $f->userId, $f->problemId, $f->submittedAt, true, $r->newVerdict, $r->newScore, $f->sequence);
        }, $this->facts($contestId));
    }

    public function start(Authenticatable $actor, int $contestId, array $versionByProblem, ?array $problemIds, ?string $ip): RejudgeBatch
    {
        $batch = DB::transaction(function () use ($actor, $contestId, $versionByProblem, $problemIds, $ip): Rejudge {
            if (Rejudge::query()->where('contest_id', $contestId)->where('status', 'running')->lockForUpdate()->exists()) {
                throw new RejudgeRefused('rejudge.refused.running');
            }
            $q = Submission::query()->where('contest_id', $contestId)
                ->whereIn('status', [SubmissionStatus::Judged->value, SubmissionStatus::Failed->value]);
            if ($problemIds !== null) {
                $q->whereIn('problem_id', $problemIds);
            }
            $count = (clone $q)->count();
            if ($count === 0) {
                throw new RejudgeRefused('rejudge.refused.nothing');
            }
            if ($count > self::MAX_ITEMS) {
                throw new RejudgeRefused('rejudge.refused.too_many');
            }
            $batch = Rejudge::query()->create([
                'contest_id' => $contestId,
                'scope' => ['problem_ids' => $problemIds, 'versions' => $versionByProblem],
                'status' => 'running',
                'requested_by' => self::id($actor),
            ]);
            $specs = [];
            foreach ($q->orderBy('id')->lockForUpdate()->get() as $s) {
                $version = $versionByProblem[$s->problem_id] ?? $s->problem_version_id;
                $spec = $specs[$version] ??= $this->problems->judgingSpecForVersion($version);
                $no = 1 + Num::int(Attempt::query()->where('submission_id', $s->id)->max('attempt_no'));
                Attempt::query()->create([
                    'submission_id' => $s->id, 'attempt_no' => $no, 'priority' => 'rejudge', 'status' => SubmissionStatus::Queued,
                    'problem_version_id' => $version, 'rejudge_batch_id' => $batch->id,
                ]);
                OutboxMessage::query()->create(['stream' => Streams::JOBS['rejudge'], 'payload' => JobPayload::for($s, $no, 'rejudge', $spec)]);
            }
            $this->audit->record(new AuditEntry(self::id($actor), 'user', 'contest.rejudge_started', 'rejudge', $batch->public_id,
                ['contest_id' => $contestId, 'submissions' => $count, 'problem_ids' => $problemIds, 'versions' => $versionByProblem], $ip));

            return $batch;
        });

        return $this->present($batch);
    }

    public function latest(int $contestId): ?RejudgeBatch
    {
        $b = Rejudge::query()->where('contest_id', $contestId)->orderByRaw("status = 'running' DESC")->orderByDesc('id')->first();

        return $b === null ? null : $this->present($b);
    }

    public function apply(Authenticatable $actor, int $contestId, string $batchId, ?string $ip): RejudgeBatch
    {
        $batch = DB::transaction(function () use ($actor, $contestId, $batchId, $ip): Rejudge {
            $b = $this->running($contestId, $batchId);
            $items = $this->items($b);
            if (array_filter($items, fn (RejudgeItem $i): bool => ! $i->final) !== []) {
                throw new RejudgeRefused('rejudge.refused.not_ready');
            }
            $changed = 0;
            // The results being replaced, so the applied rejudge can still show "before → after".
            $previous = [];
            foreach (Submission::query()->whereIn('id', Attempt::query()->where('rejudge_batch_id', $b->id)->select('submission_id'))->get() as $old) {
                $previous[$old->public_id] = [$old->verdict?->value, $old->score];
            }
            foreach (Attempt::query()->where('rejudge_batch_id', $b->id)->orderBy('submission_id')->get() as $a) {
                if ($a->verdict === null || $a->verdict->value === 'IE') {
                    continue;
                }
                $s = Submission::query()->whereKey($a->submission_id)->lockForUpdate()->firstOrFail();
                if ($s->verdict !== $a->verdict || $s->score !== $a->score) {
                    $changed++;
                }
                $s->forceFill([
                    'current_attempt_no' => $a->attempt_no,
                    'status' => $a->status,
                    'verdict' => $a->verdict,
                    'score' => $a->score,
                    'problem_version_id' => $a->problem_version_id ?? $s->problem_version_id,
                ])->save();
            }
            $b->update(['scope' => [...$b->scope, 'previous' => $previous], 'status' => 'applied', 'decided_by' => self::id($actor), 'decided_at' => now()]);
            $this->audit->record(new AuditEntry(self::id($actor), 'user', 'contest.rejudge_applied', 'rejudge', $b->public_id,
                ['contest_id' => $contestId, 'changed' => $changed, 'items' => count($items)], $ip));
            $this->observers->rejudged($contestId);

            return $b;
        });

        return $this->present($batch);
    }

    public function cancel(Authenticatable $actor, int $contestId, string $batchId, ?string $ip): void
    {
        DB::transaction(function () use ($actor, $contestId, $batchId, $ip): void {
            $b = $this->running($contestId, $batchId);
            $b->update(['status' => 'cancelled', 'decided_by' => self::id($actor), 'decided_at' => now()]);
            $this->audit->record(new AuditEntry(self::id($actor), 'user', 'contest.rejudge_cancelled', 'rejudge', $b->public_id, ['contest_id' => $contestId], $ip));
        });
    }

    private function running(int $contestId, string $batchId): Rejudge
    {
        $b = Rejudge::query()->where('contest_id', $contestId)->where('public_id', $batchId)->lockForUpdate()->first();
        if ($b === null || $b->status !== 'running') {
            throw new RejudgeRefused('rejudge.refused.not_running');
        }

        return $b;
    }

    /** @return list<RejudgeItem> */
    private function items(Rejudge $b): array
    {
        $rows = DB::table('submission_attempts as a')->join('submissions as s', 's.id', '=', 'a.submission_id')
            ->where('a.rejudge_batch_id', $b->id)->orderBy('s.id')
            ->get(['s.public_id', 's.user_id', 's.problem_id', 's.created_at', 's.verdict as old_verdict', 's.score as old_score',
                'a.status', 'a.verdict as new_verdict', 'a.score as new_score']);
        $previous = is_array($b->scope['previous'] ?? null) ? $b->scope['previous'] : [];
        $out = [];
        foreach ($rows as $r) {
            // After applying, the submission shows the new result: the old one is the snapshot taken at apply.
            $old = $previous[(string) $r->public_id] ?? [$r->old_verdict, $r->old_score];
            $oldVerdict = is_array($old) ? ($old[0] ?? null) : null;
            $oldScore = is_array($old) ? ($old[1] ?? null) : null;
            $out[] = new RejudgeItem(
                submissionId: (string) $r->public_id,
                userId: (int) $r->user_id,
                problemId: (int) $r->problem_id,
                submittedAt: CarbonImmutable::parse((string) $r->created_at),
                oldVerdict: is_string($oldVerdict) ? $oldVerdict : null,
                oldScore: is_numeric($oldScore) ? (int) $oldScore : null,
                final: in_array($r->status, ['judged', 'failed'], true),
                newVerdict: $r->new_verdict === null ? null : (string) $r->new_verdict,
                newScore: $r->new_score === null ? null : (int) $r->new_score,
            );
        }

        return $out;
    }

    private function present(Rejudge $b): RejudgeBatch
    {
        /** @var 'running'|'applied'|'cancelled' $status */
        $status = $b->status;

        return new RejudgeBatch($b->public_id, $b->contest_id, $status, CarbonImmutable::instance($b->created_at), $this->items($b));
    }

    private static function id(Authenticatable $user): int
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : throw new \LogicException('user id must be an int');
    }
}
