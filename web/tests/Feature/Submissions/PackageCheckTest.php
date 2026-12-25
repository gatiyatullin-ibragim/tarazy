<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\Authoring;
use App\Modules\Problems\Services\DemoProblems;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\PackageCheck;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\ResultApplier;
use App\Support\MessageValidator;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    flushStreams();
    fakeBucket();
    $this->teacher = userWith(Role::Teacher);
});

/** Imports a demo package as the teacher's unpublished draft. */
function draftOf($test, string $slug): ProblemVersion
{
    return app(Authoring::class)->import(app(DemoProblems::class)->package($slug), $test->teacher, null);
}

/** Feeds a judge result for every item: role → verdict (missing roles get what they expect). */
function finishCheck(PackageCheck $check, array $verdicts = []): void
{
    foreach (Submission::query()->where('package_check_id', $check->id)->get() as $s) {
        $verdict = $verdicts[$s->package_role] ?? ($s->expected_verdict === null || $s->expected_verdict === 'FAIL' ? ($s->expected_verdict === 'FAIL' ? 'WA' : 'OK') : $s->expected_verdict);
        app(ResultApplier::class)->apply(judgeResult($s->public_id, 1, $verdict));
    }
}

it('starts a check: the validator and every author solution become jobs', function (): void {
    draftOf($this, 'equal-pans');
    $this->actingAs($this->teacher)->post('/teach/problems/equal-pans/check')->assertSessionHas('status', 'problems.check_started');
    $check = PackageCheck::query()->sole();
    $items = Submission::query()->where('package_check_id', $check->id)->get()->keyBy('package_role');
    expect($items->keys()->sort()->values()->all())->toBe(['brute.py', 'greedy.cpp', 'main.cpp', 'main.py', 'validator'])
        ->and($items['validator']->kind)->toBe('validation')->and($items['brute.py']->expected_verdict)->toBe('TLE');

    $validator = app(MessageValidator::class);
    foreach (OutboxMessage::query()->get() as $row) {
        $job = $row->payload;
        expect($validator->check('judge-job', json_decode((string) json_encode($job))))->toBeNull()
            ->and($job['stop_on_first_failure'])->toBeFalse()
            ->and($job['tests'])->toHaveCount(14)
            ->and($job['checker'])->toMatchArray(['kind' => 'custom', 'language' => 'checker-cpp20']);
        // Never test contents or the jury's answers, only hashes; the checker source too.
        expect(json_encode($job))->not->toContain('fscanf');
    }
    $kinds = OutboxMessage::query()->get()->map(fn ($r) => $r->payload['kind'])->countBy()->all();
    expect($kinds)->toBe(['validate' => 1, 'judge' => 4]);
    expect(DB::table('audit_log')->where('action', 'problem.package_check_requested')->count())->toBe(1);
});

it('does not start a check while the package is incomplete', function (): void {
    $this->actingAs($this->teacher)->post('/teach/problems', ['slug' => 'empty', 'title' => 'Пусто']);
    $this->actingAs($this->teacher)->post('/teach/problems/empty/check')
        ->assertSessionHas('problems', ['problems.lint.no_tests', 'problems.lint.no_validator', 'problems.lint.no_ok_solution']);
    expect(PackageCheck::query()->count())->toBe(0);
});

it('passes only when every item gets what it expects', function (): void {
    draftOf($this, 'equal-pans');
    $this->actingAs($this->teacher)->post('/teach/problems/equal-pans/check');
    $check = PackageCheck::query()->sole();
    finishCheck($check, ['brute.py' => 'TLE']);
    expect($check->refresh()->status)->toBe('passed')->and($check->finished_at)->not->toBeNull();

    $cases = [
        'a slow solution that passes' => ['brute.py' => 'OK'],
        'a wrong solution that passes' => ['greedy.cpp' => 'OK'],
        'a main solution that fails' => ['main.cpp' => 'WA'],
        'a test the validator rejects' => ['validator' => 'RE'],
        'an internal error' => ['main.py' => 'IE'],
    ];
    foreach ($cases as $why => $verdicts) {
        $this->actingAs($this->teacher)->post('/teach/problems/equal-pans/check');
        $c = PackageCheck::query()->latest('id')->first();
        finishCheck($c, $verdicts);
        expect($c->refresh()->status)->toBe('failed', $why);
    }
});

it('treats FAIL as any verdict except OK', function (): void {
    $v = draftOf($this, 'two-weights');
    $v->solutions()->where('name', 'int32.cpp')->update(['expected' => 'FAIL']);
    foreach (['RE' => 'passed', 'OK' => 'failed'] as $verdict => $status) {
        $this->actingAs($this->teacher)->post('/teach/problems/two-weights/check');
        $c = PackageCheck::query()->latest('id')->first();
        finishCheck($c, ['int32.cpp' => $verdict]);
        expect($c->refresh()->status)->toBe($status);
    }
});

it('publishes only a version whose last check passed with the current content', function (): void {
    $v = draftOf($this, 'two-weights');
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/publish')->assertSessionHas('problems', ['problems.lint.check_not_passed']);

    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/check');
    finishCheck(PackageCheck::query()->sole());
    // A change after the check (here a new author solution) invalidates it.
    app(Authoring::class)->saveSolution($v, 'extra.py', 'python3', 'print(0)', 'WA', $this->teacher, null);
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/publish')->assertSessionHas('problems', ['problems.lint.changed_since_check']);
    $this->actingAs($this->teacher)->getJson('/teach/problems/two-weights/check')->assertOk()
        ->assertJsonPath('check.status', 'passed')
        ->assertJson(fn ($json) => $json->where('fingerprint', fn (string $f) => $f !== PackageCheck::query()->sole()->fingerprint)->etc());
    app(Authoring::class)->deleteSolution($v, 'extra.py', $this->teacher, null);

    // Back to the checked content: publishable. (The statement does not count: typo fixes need no new check.)
    app(Authoring::class)->update($v, ['statement_md' => 'Исправленное условие.'], $this->teacher, null);
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/publish')->assertSessionHas('status', 'problems.published');
    $p = Problem::query()->sole();
    expect($p->published_version_id)->toBe($v->id)->and($v->refresh()->status)->toBe('published')
        ->and(DB::table('audit_log')->where('action', 'problem.published')->where('actor_id', $this->teacher->id)->count())->toBe(1);
    // Now in the catalogue, with the corrected statement.
    $this->actingAs(userWith())->get('/problems/two-weights')->assertOk()->assertInertia(fn (Assert $pg) => $pg->where('problem.statement_html', "<p>Исправленное условие.</p>\n"));
    // Nothing more to publish or check on the published version from the editor.
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/publish')->assertNotFound();
});

it('keeps package checks out of the author\'s submissions and solved status', function (): void {
    draftOf($this, 'two-weights');
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/check');
    finishCheck(PackageCheck::query()->sole());
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/publish');
    $this->actingAs($this->teacher)->get('/submissions')->assertInertia(fn (Assert $pg) => $pg->has('submissions', 0));
    $this->actingAs($this->teacher)->get('/problems')->assertInertia(fn (Assert $pg) => $pg->where('problems.0.status', null));
    // The items themselves are the author's to open, nobody else's.
    $item = Submission::query()->where('package_role', 'main.cpp')->sole();
    $this->actingAs($this->teacher)->get("/submissions/{$item->public_id}")->assertOk();
    $this->actingAs(userWith(Role::Teacher))->get("/submissions/{$item->public_id}")->assertNotFound();
});

it('shows the check state to the author as JSON', function (): void {
    draftOf($this, 'two-weights');
    $this->actingAs($this->teacher)->getJson('/teach/problems/two-weights/check')->assertOk()->assertJsonPath('check', null)->assertJsonPath('lint', []);
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/check');
    $this->actingAs($this->teacher)->getJson('/teach/problems/two-weights/check')->assertOk()
        ->assertJsonPath('check.status', 'running')->assertJsonCount(4, 'check.items')
        ->assertJsonPath('check.items.0.kind', 'validation')->assertJsonPath('check.items.0.passed', null);
});
