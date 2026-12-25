<?php

declare(strict_types=1);

use App\Modules\Submissions\Broadcasting\SubmissionChannel;
use App\Modules\Submissions\Models\Submission;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    flushStreams();
    $this->problem = judgeableProblem();
    $this->owner = userWith();
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/problems/{$this->problem->slug}/submissions", ['language' => 'python3', 'source' => "print(1)\n"]);
    $this->submission = Submission::query()->sole();
});

it('shows a submission to its author', function (): void {
    $this->actingAs($this->owner)->get("/submissions/{$this->submission->public_id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('submissions/show')
            ->where('submission.id', $this->submission->public_id)
            ->where('submission.status', 'queued')
            ->where('submission.tests_total', 3)
            ->where('submission.queue_position', 1));
});

it('hides a submission from everyone else as if it did not exist', function (): void {
    $this->actingAs(userWith())->get("/submissions/{$this->submission->public_id}")->assertNotFound();
    $this->actingAs(userWith())->get('/submissions')
        ->assertInertia(fn (Assert $page) => $page->where('submissions', []));
});

it('lists only the author\'s submissions', function (): void {
    $this->actingAs($this->owner)->get('/submissions')
        ->assertInertia(fn (Assert $page) => $page->component('submissions/index')->has('submissions', 1)
            ->where('submissions.0.problem.title', 'Тестовая задача'));
});

it('sends guests to the login page', function (): void {
    auth()->logout();
    $this->get("/submissions/{$this->submission->public_id}")->assertRedirect('/login');
});

it('authorises the live channel only for the author', function (): void {
    $channel = new SubmissionChannel;
    expect($channel->join($this->owner, $this->submission->public_id))->toBeTrue()
        ->and($channel->join(userWith(), $this->submission->public_id))->toBeFalse()
        ->and($channel->join($this->owner, '0000000000000000000000000Z'))->toBeFalse();
});

it('requires a session for channel authorisation', function (): void {
    auth()->logout();
    $this->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-submissions.{$this->submission->public_id}"])
        ->assertRedirect('/login');
});
