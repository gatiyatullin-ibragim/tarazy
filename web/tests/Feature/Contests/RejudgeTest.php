<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\ApplyOutcome;
use App\Modules\Submissions\Services\ResultApplier;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Brief §7: "Пересуживание с предпросмотром: чьи вердикты и места изменятся. Применение – отдельным подтверждением."
 */
beforeEach(function (): void {
    flushStreams();
    $this->owner = userWith(Role::Teacher);
    $this->ann = userWith();
    $this->ben = userWith();
    $this->contest = contestWith($this->owner, [judgeableProblem(3, 'rj')], [$this->ann, $this->ben], 'icpc', -30);
    $this->applier = app(ResultApplier::class);
    // Ann: WA then OK. Ben: OK. Ben is first (fewer tries).
    $this->annWa = contestSubmit($this->ann, $this->contest, 'A');
    $this->annOk = contestSubmit($this->ann, $this->contest, 'A');
    $this->benOk = contestSubmit($this->ben, $this->contest, 'A');
    $this->applier->apply(judgeResult($this->annWa->public_id, 1, 'WA'));
    $this->applier->apply(judgeResult($this->annOk->public_id, 1, 'OK'));
    $this->applier->apply(judgeResult($this->benOk->public_id, 1, 'OK'));
    $this->base = "/teach/contests/{$this->contest->public_id}/rejudge";
});

function rejudgeAttempt(Submission $s): Attempt
{
    return Attempt::query()->where('submission_id', $s->id)->whereNotNull('rejudge_batch_id')->orderByDesc('attempt_no')->firstOrFail();
}

function boardRows(): array
{
    return test()->actingAs(test()->ann)->getJson('/api/v1/contests/'.test()->contest->public_id.'/scoreboard')->json('rows');
}

it('judges in the background, previews the changes, and applies them only when confirmed', function (): void {
    $this->actingAs($this->owner)->post($this->base, ['labels' => [], 'update' => []])->assertSessionHas('status', 'rejudge.started');
    // One rejudge job per final submission, on the rejudge queue; nothing visible has changed.
    expect(OutboxMessage::query()->where('stream', 'jobs.rejudge')->count())->toBe(3)
        ->and($this->benOk->refresh()->verdict?->value)->toBe('OK')->and($this->benOk->current_attempt_no)->toBe(1);
    $before = boardRows();

    // The rejudge finds that Ben's solution is wrong and Ann's first try was right; one rejudge hits an internal error.
    expect($this->applier->apply(judgeResult($this->benOk->public_id, 2, 'WA')))->toBe(ApplyOutcome::Applied);
    $this->applier->apply(judgeResult($this->annWa->public_id, 2, 'OK'));
    $this->applier->apply(judgeResult($this->annOk->public_id, 2, 'IE'));
    // Still nothing visible: submissions, participants' pages and the scoreboard keep the current results.
    expect($this->benOk->refresh()->verdict?->value)->toBe('OK')->and(boardRows())->toBe($before);
    $this->actingAs($this->ben)->get("/submissions/{$this->benOk->public_id}")->assertInertia(fn (Assert $p) => $p->where('submission.verdict', 'OK'));

    $this->actingAs($this->owner)->get($this->base)->assertInertia(fn (Assert $p) => $p
        ->where('batch.ready', true)->where('batch.internal_errors', 1)->has('batch.changes', 2)
        ->where('batch.changes', fn ($changes) => collect($changes)->contains(fn ($c) => $c['who'] === $this->ben->name && $c['old']['verdict'] === 'OK' && $c['new']['verdict'] === 'WA'))
        // Places: Ann moves to first, Ben drops to second.
        ->where('batch.standings', fn ($rows) => collect($rows)->contains(fn ($r) => $r['name'] === $this->ann->name && $r['after']['rank'] === 1 && $r['before']['rank'] === 2)));

    // Applying needs the explicit confirmation.
    $this->actingAs($this->owner)->post("{$this->base}/".rejudgeAttempt($this->benOk)->rejudge_batch_id.'/apply', [])->assertSessionHasErrors('confirm');
    $batch = DB::table('rejudge_batches')->sole()->public_id;
    $this->actingAs($this->owner)->post("{$this->base}/{$batch}/apply", ['confirm' => '1'])->assertSessionHas('status', 'rejudge.applied');

    expect($this->benOk->refresh()->verdict?->value)->toBe('WA')->and($this->benOk->current_attempt_no)->toBe(2)
        ->and($this->annWa->refresh()->verdict?->value)->toBe('OK')
        // IE never replaces a result.
        ->and($this->annOk->refresh()->verdict?->value)->toBe('OK')->and($this->annOk->current_attempt_no)->toBe(1);
    $rows = boardRows();
    expect($rows[0]['name'])->toBe($this->ann->name)
        // Solved on the first try, 30 minutes after the start: no penalty tries left.
        ->and($rows[0]['penalty'])->toBe(30)
        ->and(DB::table('audit_log')->whereIn('action', ['contest.rejudge_started', 'contest.rejudge_applied'])->count())->toBe(2);
    // The applied rejudge still shows what it changed.
    $this->actingAs($this->owner)->get($this->base)->assertInertia(fn (Assert $p) => $p->where('batch.status', 'applied')->has('batch.changes', 2));
});

it('cannot apply before every rejudged submission is final, and cancelling drops late results', function (): void {
    $this->actingAs($this->owner)->post($this->base, ['labels' => ['A'], 'update' => []]);
    $batch = DB::table('rejudge_batches')->sole()->public_id;
    $this->applier->apply(judgeResult($this->benOk->public_id, 2, 'WA'));
    $this->actingAs($this->owner)->post("{$this->base}/{$batch}/apply", ['confirm' => '1'])->assertSessionHas('problems', ['rejudge.refused.not_ready']);
    // A second rejudge cannot start while one is open.
    $this->actingAs($this->owner)->post($this->base, ['labels' => [], 'update' => []])->assertSessionHas('problems', ['rejudge.refused.running']);
    $this->actingAs($this->owner)->post("{$this->base}/{$batch}/cancel")->assertSessionHas('status', 'rejudge.cancelled');
    expect($this->applier->apply(judgeResult($this->annOk->public_id, 2, 'WA')))->toBe(ApplyOutcome::Stale)
        ->and($this->annOk->refresh()->verdict?->value)->toBe('OK');
    $this->actingAs($this->owner)->post("{$this->base}/{$batch}/apply", ['confirm' => '1'])->assertSessionHas('problems', ['rejudge.refused.not_running']);
});

it('is reachable only by the contest\'s jury', function (): void {
    $this->actingAs($this->ann)->get($this->base)->assertForbidden();
    $this->actingAs(userWith(Role::Teacher))->get($this->base)->assertNotFound();
    $this->actingAs(userWith(Role::Teacher))->post($this->base, ['labels' => [], 'update' => []])->assertNotFound();
    expect(DB::table('rejudge_batches')->count())->toBe(0);
});
