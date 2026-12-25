<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Submissions\Contracts\SubmissionFact;
use App\Modules\Submissions\Contracts\SubmissionObserver;
use App\Modules\Submissions\Models\Submission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/** Calls the registered SubmissionObservers (the scoreboard) for contest submissions, inside the caller's transaction. */
final class Observers
{
    public function __construct(private readonly Container $container) {}

    public static function fact(Submission $s): ?SubmissionFact
    {
        if ($s->contest_id === null) {
            return null;
        }

        return new SubmissionFact(
            submissionId: $s->public_id,
            contestId: $s->contest_id,
            userId: $s->user_id,
            problemId: $s->problem_id,
            submittedAt: CarbonImmutable::instance($s->created_at),
            final: $s->status->isFinal(),
            verdict: $s->verdict?->value,
            score: $s->score,
            sequence: $s->id,
        );
    }

    /** @return iterable<SubmissionObserver> */
    private function all(): iterable
    {
        foreach ($this->container->tagged(SubmissionObserver::SUBMISSION_OBSERVERS) as $o) {
            if ($o instanceof SubmissionObserver) {
                yield $o;
            }
        }
    }

    public function changed(Submission $s): void
    {
        $fact = self::fact($s);
        if ($fact === null) {
            return;
        }
        foreach ($this->all() as $o) {
            $o->submissionChanged($fact);
        }
    }

    public function rejudged(int $contestId): void
    {
        foreach ($this->all() as $o) {
            $o->contestRejudged($contestId);
        }
    }
}
