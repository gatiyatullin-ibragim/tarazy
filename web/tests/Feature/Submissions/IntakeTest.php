<?php

declare(strict_types=1);

use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\Streams;
use App\Support\MessageValidator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    flushStreams();
    $this->problem = judgeableProblem();
    $this->user = userWith();
});

function submitAs(mixed $test, string $key, string $source = "print(sum(map(int, input().split())))\n", string $language = 'python3'): TestResponse
{
    return $test->actingAs($test->user)->withHeader('Idempotency-Key', $key)
        ->post("/problems/{$test->problem->slug}/submissions", ['language' => $language, 'source' => $source]);
}

it('stores the submission, its first attempt and the outbox job in one go', function (): void {
    $response = submitAs($this, (string) Str::uuid());

    $s = Submission::query()->sole();
    $response->assertRedirect("/submissions/{$s->public_id}");
    expect($s->status->value)->toBe('queued')->and($s->current_attempt_no)->toBe(1)
        ->and($s->source_sha256)->toBe(hash('sha256', $s->source));
    expect(Attempt::query()->where('submission_id', $s->id)->sole()->attempt_no)->toBe(1);

    $job = OutboxMessage::query()->sole();
    expect($job->stream)->toBe(Streams::JOBS['practice']);
    // The payload is exactly what the worker validates against (contracts/v1/judge-job.schema.json).
    $payload = json_decode((string) json_encode($job->payload, JSON_THROW_ON_ERROR));
    expect(app(MessageValidator::class)->check('judge-job', $payload))->toBeNull();
    expect($job->payload['submission_id'])->toBe($s->public_id)
        ->and($job->payload['tests'])->toHaveCount(3)
        ->and($job->payload['tests'][0])->toBe(['ordinal' => 1, 'input_sha256' => hash('sha256', 'in1'), 'answer_sha256' => hash('sha256', 'out1')])
        // Practice stops at the first failed test (regression: phase 5 sent false because kind was not set on the model).
        ->and($job->payload['stop_on_first_failure'])->toBeTrue();
});

it('never puts answers or test contents into the job, only hashes', function (): void {
    submitAs($this, (string) Str::uuid());
    $raw = (string) json_encode(OutboxMessage::query()->sole()->payload);
    expect($raw)->not->toContain('out1')->not->toContain('"answer"');
});

it('returns the same submission for a repeated Idempotency-Key with the same body', function (): void {
    $key = (string) Str::uuid();
    $first = submitAs($this, $key);
    $second = submitAs($this, $key);

    expect(Submission::query()->count())->toBe(1)->and(OutboxMessage::query()->count())->toBe(1);
    expect($second->headers->get('Location'))->toBe($first->headers->get('Location'));
});

it('refuses a reused Idempotency-Key with a different body', function (): void {
    $key = (string) Str::uuid();
    submitAs($this, $key);
    submitAs($this, $key, "print(0)\n")->assertStatus(409);
    expect(Submission::query()->count())->toBe(1);
});

it('scopes Idempotency-Keys per user', function (): void {
    $key = (string) Str::uuid();
    submitAs($this, $key);
    $this->user = userWith();
    submitAs($this, $key)->assertRedirect();
    expect(Submission::query()->count())->toBe(2);
});

it('requires a UUID Idempotency-Key', function (): void {
    submitAs($this, 'not-a-uuid')->assertStatus(400);
    expect(Submission::query()->count())->toBe(0);
});

it('validates language and source size', function (): void {
    submitAs($this, (string) Str::uuid(), language: 'brainfuck')->assertSessionHasErrors('language');
    submitAs($this, (string) Str::uuid(), source: '')->assertSessionHasErrors('source');
    // 65537 bytes in 32769 characters: the byte limit of the contract applies, not the character count.
    submitAs($this, (string) Str::uuid(), source: str_repeat('ж', 32769))->assertStatus(422);
    expect(Submission::query()->count())->toBe(0);
});

it('does not accept submissions to unpublished or unknown problems', function (): void {
    unpublish($this->problem);
    submitAs($this, (string) Str::uuid())->assertNotFound();
});

it('limits submissions per minute per user', function (): void {
    for ($i = 0; $i < 6; $i++) {
        submitAs($this, (string) Str::uuid(), "print({$i})\n")->assertRedirect();
    }
    submitAs($this, (string) Str::uuid(), "print(7)\n")->assertStatus(429);
    expect(Submission::query()->count())->toBe(6);
});

it('answers 503 with Retry-After when the judges are too far behind', function (): void {
    config()->set('judge.practice_max_lag', 2);
    $streams = app(Streams::class);
    $streams->ensureGroup(Streams::JOBS['practice'], Streams::WORKER_GROUP);
    foreach (range(1, 3) as $i) {
        $streams->add(Streams::JOBS['practice'], '{}');
    }

    submitAs($this, (string) Str::uuid())->assertStatus(503)->assertHeader('Retry-After', '60');
    expect(Submission::query()->count())->toBe(0);
});

it('computes no lag before any stream exists', function (): void {
    expect(app(Streams::class)->jobLag())->toBe(0);
});

it('requires a verified account', function (): void {
    $this->user->forceFill(['email_verified_at' => null])->save();
    submitAs($this, (string) Str::uuid())->assertRedirect('/email/verify');
});
