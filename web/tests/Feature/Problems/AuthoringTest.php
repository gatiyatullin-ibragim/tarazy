<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\Authoring;
use App\Modules\Submissions\Models\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->bucket = fakeBucket();
    $this->teacher = userWith(Role::Teacher);
});

function audits(string $action): int
{
    return DB::table('audit_log')->where('action', $action)->count();
}

function createProblem($test, string $slug = 'scales'): Problem
{
    $test->actingAs($test->teacher)->post('/teach/problems', ['slug' => $slug, 'title' => 'Весы'])->assertRedirect("/teach/problems/{$slug}");

    return Problem::query()->where('slug', $slug)->sole();
}

function zipUpload(array $files, string $name = 'package.zip'): UploadedFile
{
    return new UploadedFile(zipOf($files), $name, 'application/zip', null, true);
}

it('lets only teachers and admins author problems', function (): void {
    $this->actingAs(userWith())->get('/teach/problems')->assertForbidden();
    $this->actingAs(userWith())->post('/teach/problems', ['slug' => 'x', 'title' => 'X'])->assertForbidden();
    $this->actingAs(userWith())->post('/teach/problems/preview', ['markdown' => 'x'])->assertForbidden();
    $this->actingAs($this->teacher)->get('/teach/problems')->assertOk()->assertInertia(fn (Assert $p) => $p->component('teach/index'));
    $this->actingAs(userWith(Role::Admin))->get('/teach/problems')->assertOk();
});

it('creates a problem with a first draft and audits it', function (): void {
    $p = createProblem($this);
    expect($p->author_id)->toBe($this->teacher->id)->and($p->published_version_id)->toBeNull()
        ->and($p->versions()->sole()->only(['number', 'status', 'title']))->toBe(['number' => 1, 'status' => 'draft', 'title' => 'Весы'])
        ->and(audits('problem.created'))->toBe(1);
    $this->actingAs($this->teacher)->post('/teach/problems', ['slug' => 'scales', 'title' => 'Again'])->assertSessionHasErrors('slug');
    $this->actingAs($this->teacher)->post('/teach/problems', ['slug' => 'Bad Slug', 'title' => 'X'])->assertSessionHasErrors('slug');
});

it('hides a problem from other teachers but not from admins', function (): void {
    createProblem($this);
    $other = userWith(Role::Teacher);
    $this->actingAs($other)->get('/teach/problems/scales')->assertNotFound();
    $this->actingAs($other)->put('/teach/problems/scales', [])->assertNotFound();
    $this->actingAs($other)->post('/teach/problems/scales/solutions', [])->assertNotFound();
    $this->actingAs($other)->get('/teach/problems/scales/check')->assertNotFound();
    $this->actingAs($other)->post('/teach/problems/scales/publish')->assertNotFound();
    $this->actingAs($other)->get('/teach/problems')->assertInertia(fn (Assert $p) => $p->has('problems', 0));
    $this->actingAs(userWith(Role::Admin))->get('/teach/problems/scales')->assertOk();
    // A draft is never visible in the catalogue.
    $this->actingAs(userWith())->get('/problems/scales')->assertNotFound();
});

it('edits a draft: statement, limits, checker and validator, sanitised and audited', function (): void {
    createProblem($this);
    $this->actingAs($this->teacher)->put('/teach/problems/scales', [
        'title' => 'Весы', 'statement_md' => 'Найдите $a+b$.'."\n\n<script>alert(1)</script>",
        'cpu_ms' => 2000, 'wall_ms' => 4000, 'memory_kib' => 131072, 'output_kib' => 1024,
        'checker' => 'custom', 'checker_source' => 'int main(){return 0;}',
        'validator_language' => 'python3', 'validator_source' => 'import sys',
    ])->assertRedirect();
    $v = ProblemVersion::query()->sole();
    expect($v->statement_html)->toContain('<span class="math">a&#43;b</span>')->not->toContain('<script')
        ->and($v->checker_language)->toBe('checker-cpp20')
        ->and($v->checker_source_sha256)->toBe(hash('sha256', 'int main(){return 0;}'))
        ->and($this->bucket[$v->checker_source_sha256])->toBe('int main(){return 0;}');
    $diff = json_decode((string) DB::table('audit_log')->where('action', 'problem.updated')->value('diff'), true);
    expect($diff['fields'])->toContain('statement_md')->toContain('checker_source')->not->toContain('statement_html');

    // Wall time below CPU time is refused; float needs an epsilon.
    $this->actingAs($this->teacher)->put('/teach/problems/scales', ['title' => 'x', 'statement_md' => 'x', 'cpu_ms' => 2000, 'wall_ms' => 1000, 'memory_kib' => 131072, 'output_kib' => 1, 'checker' => 'float'])
        ->assertSessionHasErrors(['wall_ms', 'float_epsilon']);
});

it('uploads tests, adds one by hand, marks samples and sets subtasks', function (): void {
    createProblem($this);
    $this->actingAs($this->teacher)->post('/teach/problems/scales/tests', ['tests' => zipUpload(['tests/01.in' => "1 2\n", 'tests/01.ans' => "3\n", 'tests/02.in' => "5 5\n", 'tests/02.ans' => "10\n"])])
        ->assertSessionHas('status', 'problems.tests_saved');
    $this->actingAs($this->teacher)->post('/teach/problems/scales/tests/add', ['input' => "7 8\r\n", 'answer' => '15', 'sample' => false])->assertRedirect();
    $v = ProblemVersion::query()->sole();
    expect($v->tests()->pluck('ordinal')->all())->toBe([1, 2, 3])
        ->and($v->tests()->where('is_sample', true)->pluck('ordinal')->all())->toBe([1])
        ->and($this->bucket[$v->tests()->where('ordinal', 3)->value('input_sha256')])->toBe("7 8\n")
        ->and($this->bucket[$v->tests()->where('ordinal', 3)->value('answer_sha256')])->toBe("15\n");

    $this->actingAs($this->teacher)->put('/teach/problems/scales/samples', ['samples' => [2, 3]])->assertRedirect();
    expect($v->tests()->where('is_sample', true)->pluck('ordinal')->all())->toBe([2, 3]);

    $this->actingAs($this->teacher)->put('/teach/problems/scales/subtasks', ['subtasks' => [['title' => 'A', 'points' => 40, 'tests' => '1-2'], ['points' => 60, 'tests' => '1-3']]])->assertRedirect();
    expect($v->subtasks()->get()->map->only(['number', 'points', 'tests'])->all())->toBe([['number' => 1, 'points' => 40, 'tests' => [1, 2]], ['number' => 2, 'points' => 60, 'tests' => [1, 2, 3]]]);
    $this->actingAs($this->teacher)->put('/teach/problems/scales/subtasks', ['subtasks' => [['points' => 100, 'tests' => '1-9']]])->assertSessionHasErrors('subtasks.0.tests');

    // A zip with anything but tests is refused, and nothing changes.
    $this->actingAs($this->teacher)->post('/teach/problems/scales/tests', ['tests' => zipUpload(['../x.in' => '1'])])->assertSessionHas('problems');
    expect($v->tests()->count())->toBe(3)->and(audits('problem.tests_replaced'))->toBe(1)->and(audits('problem.test_added'))->toBe(1);
});

it('saves and removes author solutions', function (): void {
    createProblem($this);
    $this->actingAs($this->teacher)->post('/teach/problems/scales/solutions', ['name' => 'main.py', 'language' => 'python3', 'source' => 'print(1)', 'expected' => 'OK'])->assertRedirect();
    $this->actingAs($this->teacher)->post('/teach/problems/scales/solutions', ['name' => 'main.py', 'language' => 'python3', 'source' => 'print(2)', 'expected' => 'WA'])->assertRedirect();
    $this->actingAs($this->teacher)->post('/teach/problems/scales/solutions', ['name' => '../x', 'language' => 'python3', 'source' => 'x', 'expected' => 'OK'])->assertSessionHasErrors('name');
    $this->actingAs($this->teacher)->post('/teach/problems/scales/solutions', ['name' => 'x.rb', 'language' => 'ruby', 'source' => 'x', 'expected' => 'PE'])->assertSessionHasErrors(['language', 'expected']);
    $v = ProblemVersion::query()->sole();
    expect($v->solutions()->get(['name', 'source', 'expected'])->toArray())->toBe([['name' => 'main.py', 'source' => 'print(2)', 'expected' => 'WA']]);
    $this->actingAs($this->teacher)->delete('/teach/problems/scales/solutions/main.py')->assertRedirect();
    expect($v->solutions()->count())->toBe(0)->and(audits('problem.solution_saved'))->toBe(2)->and(audits('problem.solution_deleted'))->toBe(1);
});

it('imports a package as a new problem and later as a new draft of it', function (): void {
    $files = demoFiles('two-weights');
    $this->actingAs($this->teacher)->post('/teach/problems/import', ['package' => zipUpload($files)])->assertRedirect('/teach/problems/two-weights');
    $p = Problem::query()->where('slug', 'two-weights')->sole();
    expect($p->author_id)->toBe($this->teacher->id)->and($p->versions()->sole()->tests()->count())->toBe(12)->and(audits('problem.imported'))->toBe(1);
    app(Authoring::class)->publishUnchecked($p->versions()->sole(), 'test');

    $files['statement.md'] = 'Новое условие.';
    $this->actingAs($this->teacher)->post('/teach/problems/import', ['package' => zipUpload($files)])->assertRedirect();
    expect($p->versions()->pluck('status', 'number')->all())->toBe([1 => 'published', 2 => 'draft'])
        ->and($p->versions()->where('number', 2)->value('statement_md'))->toBe('Новое условие.');

    // Someone else's slug is never overwritten.
    $other = userWith(Role::Teacher);
    $this->actingAs($other)->post('/teach/problems/import', ['package' => zipUpload($files)])->assertSessionHas('problems', ['problems.import.slug_taken']);
    expect($p->versions()->count())->toBe(2);
    // A broken package explains itself.
    $this->actingAs($this->teacher)->post('/teach/problems/import', ['package' => zipUpload(['problem.json' => '{}'])])
        ->assertSessionHas('problems', fn (array $p) => str_starts_with($p[0], 'problem.json does not match the format'));
});

it('freezes published versions in the database, not only in the code', function (): void {
    fakeBucket();
    $this->artisan('tarazy:demo-problems', ['--only' => ['two-weights']])->assertSuccessful();
    $v = ProblemVersion::query()->sole();
    $attempts = [
        fn () => DB::table('problem_versions')->where('id', $v->id)->update(['title' => 'changed']),
        fn () => DB::table('problem_versions')->where('id', $v->id)->delete(),
        fn () => DB::table('problem_tests')->where('version_id', $v->id)->update(['answer_sha256' => str_repeat('a', 64)]),
        fn () => DB::table('problem_tests')->where('version_id', $v->id)->delete(),
        fn () => DB::table('problem_tests')->insert(['version_id' => $v->id, 'ordinal' => 99, 'input_sha256' => str_repeat('a', 64), 'answer_sha256' => str_repeat('a', 64), 'input_bytes' => 1, 'answer_bytes' => 1]),
        fn () => DB::table('problem_solutions')->where('version_id', $v->id)->update(['expected' => 'WA']),
        fn () => DB::table('problem_subtasks')->insert(['version_id' => $v->id, 'number' => 1, 'points' => 100, 'tests' => '{1}']),
    ];
    foreach ($attempts as $i => $attempt) {
        try {
            DB::transaction($attempt);
            $this->fail("attempt {$i} changed a published version");
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }
    }
    // A problem can only point at a published version of itself.
    $draft = ProblemVersion::query()->create(['problem_id' => $v->problem_id, 'number' => 2, 'title' => 'd', 'status' => 'draft']);
    expect(fn () => DB::transaction(fn () => DB::table('problems')->update(['published_version_id' => $draft->id])))->toThrow(QueryException::class);
});

it('creates a new version from the published one and keeps old submissions on their version', function (): void {
    $this->artisan('tarazy:demo-problems', ['--only' => ['two-weights']])->assertSuccessful();
    $p = Problem::query()->sole();
    $p->update(['author_id' => $this->teacher->id]);
    $v1 = $p->publishedVersion;
    $student = userWith();
    $this->actingAs($student)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post('/problems/two-weights/submissions', ['language' => 'python3', 'source' => 'print(1)'])->assertRedirect();
    $old = Submission::query()->sole();
    expect($old->problem_version_id)->toBe($v1?->id);

    $this->actingAs($this->teacher)->put('/teach/problems/two-weights', [])->assertStatus(409);
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/draft')->assertRedirect();
    $v2 = $p->versions()->where('status', 'draft')->sole();
    expect($v2->number)->toBe(2)->and($v2->tests()->count())->toBe(12)->and($v2->solutions()->count())->toBe(3);
    // Asking again returns the same draft.
    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/draft');
    expect($p->versions()->count())->toBe(2);

    $this->actingAs($this->teacher)->put('/teach/problems/two-weights', [
        'title' => 'Две гири (v2)', 'statement_md' => 'Новое', 'cpu_ms' => 3000, 'wall_ms' => 6000, 'memory_kib' => 262144,
        'output_kib' => 1024, 'checker' => 'tokens', 'validator_language' => 'python3', 'validator_source' => 'import sys',
    ])->assertRedirect();
    // The catalogue still shows version 1 until version 2 is published.
    $this->actingAs($student)->get('/problems/two-weights')->assertInertia(fn (Assert $pg) => $pg->where('problem.title', 'Две гири')->where('problem.version', 1));
    app(Authoring::class)->publishUnchecked($v2->refresh(), 'test');
    $this->actingAs($student)->get('/problems/two-weights')->assertInertia(fn (Assert $pg) => $pg->where('problem.version', 2)->where('problem.cpu_ms', 3000));
    // The old submission still shows the limits it was judged with.
    $this->actingAs($student)->get("/submissions/{$old->public_id}")->assertInertia(fn (Assert $pg) => $pg->where('submission.limits.cpu_ms', 1000));

    $this->actingAs($this->teacher)->post('/teach/problems/two-weights/draft');
    $this->actingAs($this->teacher)->delete('/teach/problems/two-weights/draft')->assertRedirect();
    expect($p->versions()->pluck('status')->all())->toBe(['published', 'published'])->and(audits('problem.draft_discarded'))->toBe(1);
});

it('renders a sanitised preview', function (): void {
    $this->actingAs($this->teacher)->postJson('/teach/problems/preview', ['markdown' => '$x$ <img src=x onerror=alert(1)>'])
        ->assertOk()->assertJsonPath('html', "<p><span class=\"math\">x</span> &lt;img src&#61;x onerror&#61;alert(1)&gt;</p>\n");
});

it('updates topics and difficulty', function (): void {
    createProblem($this);
    $this->actingAs($this->teacher)->put('/teach/problems/scales/catalogue', ['topics' => ['dp', 'greedy'], 'difficulty' => 4])->assertRedirect();
    expect(Problem::query()->sole()->only(['topics', 'difficulty']))->toBe(['topics' => ['dp', 'greedy'], 'difficulty' => 4]);
    $this->actingAs($this->teacher)->put('/teach/problems/scales/catalogue', ['topics' => ['DP!'], 'difficulty' => 9])->assertSessionHasErrors(['topics.0', 'difficulty']);
});
