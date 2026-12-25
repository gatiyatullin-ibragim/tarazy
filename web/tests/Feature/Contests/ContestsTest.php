<?php

declare(strict_types=1);

use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\ContestRefused;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\ResultApplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    flushStreams();
    $this->owner = userWith(Role::Teacher);
    $this->student = userWith();
    $this->outsider = userWith();
    $this->problem = judgeableProblem(3, 'contest-a');
});

afterEach(fn () => Carbon::setTestNow());

function settings(array $override = []): array
{
    return [
        'title' => 'Весенний тур', 'rules' => 'icpc',
        'starts_at' => now()->addHour()->toIso8601String(), 'ends_at' => now()->addHours(4)->toIso8601String(),
        'freeze_at' => now()->addHours(3)->toIso8601String(), 'penalty_minutes' => 20, 'penalize_ce' => false, ...$override,
    ];
}

it('lets a teacher create a contest, add problems and participants, all audited', function (): void {
    $this->actingAs($this->owner)->post('/teach/contests', settings())->assertRedirect();
    $c = Contest::query()->sole();
    $this->actingAs($this->owner)->post("/teach/contests/{$c->public_id}/problems", ['slug' => 'contest-a'])->assertSessionHas('status');
    $this->actingAs($this->owner)->post("/teach/contests/{$c->public_id}/participants", ['emails' => "{$this->student->email}\nnobody@example.test"])
        ->assertSessionHas('problems', ['groups.unknown_emails', 'nobody@example.test']);
    expect($c->problems()->pluck('label')->all())->toBe(['A'])
        ->and(DB::table('contest_participants')->where('contest_id', $c->id)->pluck('user_id')->all())->toBe([$this->student->id])
        ->and(audits('contest.created') + audits('contest.problem_added') + audits('contest.participants_added'))->toBe(3);
    // Students cannot reach the jury pages; another teacher does not see the contest.
    $this->actingAs($this->student)->get("/teach/contests/{$c->public_id}")->assertForbidden();
    $this->actingAs(userWith(Role::Teacher))->get("/teach/contests/{$c->public_id}")->assertNotFound();
    $this->actingAs(userWith(Role::Admin))->get("/teach/contests/{$c->public_id}")->assertOk();
});

it('adds the members of a group as participants', function (): void {
    $this->actingAs($this->owner)->post('/teach/groups', ['name' => 'ИС-21'])->assertRedirect();
    $group = DB::table('groups')->sole();
    $this->actingAs($this->owner)->post("/teach/groups/{$group->public_id}/members", ['emails' => "{$this->student->email}, {$this->outsider->email}"])->assertSessionHas('status');
    $this->actingAs(userWith(Role::Teacher))->get("/teach/groups/{$group->public_id}")->assertNotFound();
    $c = contestWith($this->owner, [$this->problem], [], 'icpc', 60);
    $this->actingAs($this->owner)->post("/teach/contests/{$c->public_id}/participants/group", ['group' => $group->public_id])->assertSessionHas('status', 'contests.participants_added');
    expect(DB::table('contest_participants')->where('contest_id', $c->id)->count())->toBe(2)
        ->and(audits('group.created') + audits('group.members_added'))->toBe(2);
    // Someone else's group cannot be used.
    $otherTeacher = userWith(Role::Teacher);
    $other = contestWith($otherTeacher, [$this->problem], [], 'icpc', 60);
    expect(fn () => app(ContestAdmin::class)->addGroup($otherTeacher, $other, $group->public_id, null))->toThrow(ContestRefused::class);
});

it('hides a contest and its problems from everyone but participants and the jury', function (): void {
    $bucket = fakeBucket();
    $bucket[hash('sha256', 'in1')] = 'in1';
    $bucket[hash('sha256', 'out1')] = 'out1';
    $c = contestWith($this->owner, [$this->problem], [$this->student], 'icpc', 30);
    $this->actingAs($this->outsider)->get("/contests/{$c->public_id}")->assertNotFound();
    $this->actingAs($this->outsider)->get("/contests/{$c->public_id}/scoreboard")->assertNotFound();
    $this->actingAs($this->outsider)->getJson("/api/v1/contests/{$c->public_id}/scoreboard")->assertNotFound();
    // Before the start the participant sees the contest but not its problems; the jury sees them.
    $this->actingAs($this->student)->get("/contests/{$c->public_id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('contest.phase', 'upcoming')->where('problems', []));
    $this->actingAs($this->student)->get("/contests/{$c->public_id}/problems/A")->assertNotFound();
    $this->actingAs($this->owner)->get("/contests/{$c->public_id}/problems/A")->assertOk();
    $this->actingAs($this->student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/contests/{$c->public_id}/problems/A/submissions", ['language' => 'python3', 'source' => 'print(1)'])->assertForbidden();
    $this->actingAs($this->outsider)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/contests/{$c->public_id}/problems/A/submissions", ['language' => 'python3', 'source' => 'print(1)'])->assertNotFound();
});

it('accepts contest submissions on the pinned version with contest priority, until the participant\'s end', function (): void {
    $c = contestWith($this->owner, [$this->problem], [$this->student], 'icpc', -10);
    $this->actingAs($this->student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/contests/{$c->public_id}/problems/A/submissions", ['language' => 'python3', 'source' => 'print(1)'])->assertRedirect();
    $s = Submission::query()->sole();
    $job = OutboxMessage::query()->sole();
    expect($s->contest_id)->toBe($c->id)->and($s->problem_version_id)->toBe($this->problem->published_version_id)
        ->and($job->stream)->toBe('jobs.contest')->and($job->payload['priority'])->toBe('contest')
        ->and($job->payload['stop_on_first_failure'])->toBeTrue();
    // The jury sees the submission; another participant does not.
    $this->actingAs($this->owner)->get("/submissions/{$s->public_id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('submission.own', false)->where('submission.contest.label', 'A'));
    $this->actingAs($this->outsider)->get("/submissions/{$s->public_id}")->assertNotFound();
    $this->actingAs($this->owner)->get("/teach/contests/{$c->public_id}/submissions")->assertOk()->assertInertia(fn (Assert $p) => $p->has('submissions', 1));
    $this->actingAs($this->student)->get("/teach/contests/{$c->public_id}/submissions")->assertForbidden();

    Carbon::setTestNow($c->ends_at->addMinutes(5));
    $this->actingAs($this->student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/contests/{$c->public_id}/problems/A/submissions", ['language' => 'python3', 'source' => 'print(2)'])->assertForbidden();
    // Ten extra minutes for this participant reopen it.
    app(ContestAdmin::class)->setExtraMinutes($this->owner, $c, $this->student->id, 10, null);
    $this->actingAs($this->student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/contests/{$c->public_id}/problems/A/submissions", ['language' => 'python3', 'source' => 'print(2)'])->assertRedirect();
});

it('keeps a problem kept out of the catalogue reachable only through contests', function (): void {
    $this->problem->update(['listed' => false]);
    $this->actingAs($this->student)->get('/problems/contest-a')->assertNotFound();
    $this->actingAs($this->student)->get('/problems')->assertInertia(fn (Assert $p) => $p->has('problems', 0));
    $this->actingAs($this->student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post('/problems/contest-a/submissions', ['language' => 'python3', 'source' => 'print(1)'])->assertNotFound();
    // Another teacher cannot put it into their contest; its author can.
    $other = userWith(Role::Teacher);
    $c = contestWith($other, [], [], 'icpc', 60);
    expect(fn () => app(ContestAdmin::class)->addProblem($other, $c, 'contest-a', null))->toThrow(ContestRefused::class);
    $this->problem->update(['author_id' => $this->owner->id]);
    $mine = contestWith($this->owner, [], [], 'icpc', 60);
    app(ContestAdmin::class)->addProblem($this->owner, $mine, 'contest-a', null);
    expect($mine->problems()->count())->toBe(1);
});

it('scores IOI submissions by subtasks, running every test', function (): void {
    withSubtasks($this->problem, [[30, [1]], [70, [1, 2, 3]]]);
    $c = contestWith($this->owner, [$this->problem], [$this->student], 'ioi', -10);
    $s = contestSubmit($this->student, $c, 'A');
    expect(OutboxMessage::query()->sole()->payload['stop_on_first_failure'])->toBeFalse();
    app(ResultApplier::class)->apply(judgeResult($s->public_id, 1, 'WA'));
    expect($s->refresh()->score)->toBe(30);
    $board = $this->actingAs($this->student)->getJson("/api/v1/contests/{$c->public_id}/scoreboard")->json();
    expect($board['rows'][0])->toMatchArray(['score' => 30])->and($board['rows'][0]['cells']['A'])->toMatchArray(['score' => 30, 'tried' => true]);
});

it('fixes rules, start and problems once the contest has started, but allows an extension', function (): void {
    $c = contestWith($this->owner, [$this->problem], [$this->student], 'icpc', -10);
    $admin = app(ContestAdmin::class);
    $data = fn (array $o = []) => [
        'title' => $c->title, 'rules' => $c->rules, 'starts_at' => $c->starts_at, 'ends_at' => $c->ends_at,
        'freeze_at' => null, 'penalty_minutes' => 20, 'penalize_ce' => false, ...$o,
    ];
    expect(fn () => $admin->update($this->owner, $c, $data(['rules' => 'ioi']), null))->toThrow(ContestRefused::class)
        ->and(fn () => $admin->update($this->owner, $c, $data(['penalty_minutes' => 10]), null))->toThrow(ContestRefused::class)
        ->and(fn () => $admin->addProblem($this->owner, $c, 'contest-a', null))->toThrow(ContestRefused::class)
        ->and(fn () => $admin->removeParticipant($this->owner, $c, $this->student->id, null))->toThrow(ContestRefused::class)
        ->and(fn () => $admin->update($this->owner, $c, $data(['ends_at' => CarbonImmutable::now()->subMinute()]), null))->toThrow(ContestRefused::class);
    $admin->update($this->owner, $c, $data(['ends_at' => $c->ends_at->addMinutes(30)]), null);
    expect($c->refresh()->ends_at->equalTo($c->starts_at->addMinutes(330)))->toBeTrue();
    $admin->endNow($this->owner, $c, null);
    expect($c->refresh()->hasEnded())->toBeTrue()->and(audits('contest.ended_early'))->toBe(1);
});

it('refuses a schedule that makes no sense', function (array $override): void {
    $this->actingAs($this->owner)->post('/teach/contests', settings($override))->assertSessionHas('problems');
    expect(Contest::query()->count())->toBe(0);
})->with([
    'end before start' => [['ends_at' => now()->subHour()->toIso8601String()]],
    'freeze after end' => [['freeze_at' => now()->addHours(5)->toIso8601String()]],
    'start in the past' => [['starts_at' => now()->subHour()->toIso8601String()]],
    'longer than 30 days' => [['ends_at' => now()->addDays(40)->toIso8601String()]],
]);

it('takes questions from participants and answers privately or to everyone', function (): void {
    $c = contestWith($this->owner, [$this->problem], [$this->student, $this->outsider], 'icpc', -10);
    $this->actingAs($this->student)->post("/contests/{$c->public_id}/questions", ['label' => 'A', 'question' => 'Можно ли n = 0?'])->assertSessionHas('status');
    $q = DB::table('contest_clarifications')->sole();
    $this->actingAs($this->outsider)->get("/contests/{$c->public_id}")->assertInertia(fn (Assert $p) => $p->has('questions', 0));
    $this->actingAs($this->owner)->put("/teach/contests/{$c->public_id}/questions/{$q->public_id}", ['answer' => 'Нет.', 'public' => true])->assertSessionHas('status');
    $this->actingAs($this->outsider)->get("/contests/{$c->public_id}")->assertInertia(fn (Assert $p) => $p->has('questions', 1)->where('questions.0.answer', 'Нет.')->where('questions.0.mine', false));
    $this->actingAs($this->owner)->post("/teach/contests/{$c->public_id}/announcements", ['body' => 'В задаче A уточнено условие.']);
    $this->actingAs($this->student)->get("/contests/{$c->public_id}")->assertInertia(fn (Assert $p) => $p->has('announcements', 1));
    expect(audits('contest.question_answered') + audits('contest.announced'))->toBe(2);
});

it('exports results as CSV that spreadsheets will not execute, and audits it', function (): void {
    $evil = userWith();
    $evil->forceFill(['name' => '=HYPERLINK("http://evil.example","x")'])->save();
    $c = contestWith($this->owner, [$this->problem], [$this->student, $evil], 'icpc', -10);
    $s = contestSubmit($evil, $c, 'A');
    app(ResultApplier::class)->apply(judgeResult($s->public_id, 1, 'OK'));
    $csv = $this->actingAs($this->owner)->get("/teach/contests/{$c->public_id}/results.csv")->assertOk()->streamedContent();
    expect($csv)->toContain('"\'=HYPERLINK(""http://evil.example"",""x"")"')
        ->and($csv)->toContain('"rank","name","email","solved","penalty","A tries","A minute"')
        ->and(audits('contest.results_exported'))->toBe(1);
    $this->actingAs($this->student)->get("/teach/contests/{$c->public_id}/results.csv")->assertForbidden();
});
