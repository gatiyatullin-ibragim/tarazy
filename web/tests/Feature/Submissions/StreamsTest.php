<?php

declare(strict_types=1);

use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\OutboxRelay;
use App\Modules\Submissions\Services\ResultApplier;
use App\Modules\Submissions\Services\Streams;
use App\Modules\Submissions\Services\SubmissionIntake;
use Illuminate\Support\Str;

beforeEach(function (): void {
    flushStreams();
    $this->problem = judgeableProblem();
    $this->user = userWith();
    $this->streams = app(Streams::class);
    $this->redis = $this->streams->client();
});

it('relays committed outbox rows to the job stream once', function (): void {
    $intake = app(SubmissionIntake::class);
    foreach (range(1, 3) as $i) {
        $intake->submit($this->user->id, $this->problem->id, 'python3', "print({$i})\n", (string) Str::uuid());
    }
    $relay = app(OutboxRelay::class);
    expect($relay->publishBatch())->toBe(3)->and($relay->publishBatch())->toBe(0);
    expect($this->redis->xLen(Streams::JOBS['practice']))->toBe(3);
    expect(OutboxMessage::query()->whereNull('published_at')->count())->toBe(0);

    $entries = $this->redis->xRange(Streams::JOBS['practice'], '-', '+');
    $first = json_decode((string) array_values($entries)[0]['payload'], true);
    expect($first['submission_id'])->toBe(Submission::query()->orderBy('id')->first()?->public_id);
});

it('applies results from the stream, acknowledges them and parks invalid ones', function (): void {
    [$s] = app(SubmissionIntake::class)->submit($this->user->id, $this->problem->id, 'python3', "print(1)\n", (string) Str::uuid());
    $this->streams->ensureGroup(Streams::RESULTS, Streams::WEB_GROUP);
    $this->redis->xAdd(Streams::RESULTS, '*', ['payload' => json_encode(judgeResult($s->public_id, 1, 'WA'))]);
    $this->redis->xAdd(Streams::RESULTS, '*', ['payload' => json_encode(judgeResult($s->public_id, 1, 'OK'))]);
    $this->redis->xAdd(Streams::RESULTS, '*', ['payload' => '{"schema":"tarazy.judge-result/1"}']);

    $this->artisan('tarazy:results', ['--once' => true, '--consumer' => 'test'])->assertSuccessful();

    expect($s->refresh()->verdict?->value)->toBe('WA');
    $pending = $this->redis->xPending(Streams::RESULTS, Streams::WEB_GROUP);
    expect($pending[0] ?? null)->toBe(0);
    expect($this->redis->xLen('results.invalid'))->toBe(1);
});

it('reconciles to zero after everything is judged', function (): void {
    [$s] = app(SubmissionIntake::class)->submit($this->user->id, $this->problem->id, 'python3', "print(1)\n", (string) Str::uuid());
    $this->artisan('tarazy:reconcile', ['--idle' => 0])->assertFailed();
    app(OutboxRelay::class)->publishBatch();
    app(ResultApplier::class)->apply(judgeResult($s->public_id, 1));
    $this->artisan('tarazy:reconcile', ['--idle' => 0])->assertSuccessful();
});
