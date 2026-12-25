<?php

declare(strict_types=1);

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\DemoProblems;
use App\Modules\Problems\Services\Package\PackageArchive;
use App\Modules\Problems\Services\Package\PackageFormat;
use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Models\Submission;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

it('has twelve demo packages that all pass the package format', function (): void {
    $demo = app(DemoProblems::class);
    expect($demo->slugs())->toHaveCount(12);
    $kinds = [];
    foreach ($demo->slugs() as $slug) {
        $p = $demo->package($slug);
        $kinds[$p->checker['kind']] = true;
        expect($p->tests)->not->toBeEmpty()
            ->and(array_column($p->solutions, 'expected'))->toContain('OK')
            ->and($p->difficulty)->toBeBetween(1, 5);
        unset($p);
        gc_collect_cycles();
    }
    // Every kind of checking is demonstrated.
    expect(array_keys($kinds))->toEqualCanonicalizing(['tokens', 'exact', 'float', 'custom']);
});

it('installs demo problems with content-addressed tests, idempotently', function (): void {
    $bucket = fakeBucket();
    $this->artisan('tarazy:demo-problems', ['--only' => ['two-weights', 'equal-pans']])->assertSuccessful();

    expect(Problem::query()->orderBy('slug')->pluck('slug')->all())->toBe(['equal-pans', 'two-weights'])
        ->and(Problem::query()->whereNull('published_version_id')->count())->toBe(0);
    foreach (ProblemTest::query()->get() as $t) {
        expect(hash('sha256', $bucket[$t->input_sha256]))->toBe($t->input_sha256)
            ->and(strlen($bucket[$t->answer_sha256]))->toBe($t->answer_bytes);
    }
    $checker = ProblemVersion::query()->where('checker', 'custom')->sole();
    expect($bucket[$checker->checker_source_sha256])->toBe($checker->checker_source);
    $objects = count($bucket);
    $versions = ProblemVersion::query()->count();

    // Same seeds, same tests, same hashes: a second run changes nothing.
    $this->artisan('tarazy:demo-problems', ['--only' => ['two-weights', 'equal-pans']])->assertSuccessful()
        ->expectsOutput('unchanged two-weights');
    expect(count($bucket))->toBe($objects)->and(ProblemVersion::query()->count())->toBe($versions);
    // Unchecked publication is audited as such.
    expect(DB::table('audit_log')->where('action', 'problem.published')->where('actor_kind', 'console')->count())->toBe(2);
});

it('exports the demo packages as zips the importer accepts', function (): void {
    $dir = sys_get_temp_dir().'/tarazy-export-'.bin2hex(random_bytes(4));
    $this->artisan('tarazy:demo-problems', ['--export' => $dir])->assertSuccessful();
    expect(glob("{$dir}/*.zip"))->toHaveCount(12);
    $files = PackageArchive::read("{$dir}/mobile.zip");
    expect(app(PackageFormat::class)->parse($files)->slug)->toBe('mobile');
});

it('shows the catalogue with search, topic and difficulty filters and the solved status', function (): void {
    fakeBucket();
    $this->artisan('tarazy:demo-problems', ['--only' => ['two-weights', 'heaviest-box', 'equal-pans']])->assertSuccessful();
    $user = userWith();
    $two = Problem::query()->where('slug', 'two-weights')->sole();
    $box = Problem::query()->where('slug', 'heaviest-box')->sole();
    foreach ([[$two, 'OK'], [$box, 'WA']] as [$p, $verdict]) {
        Submission::query()->create([
            'user_id' => $user->id, 'problem_id' => $p->id, 'problem_version_id' => $p->published_version_id,
            'language' => 'python3', 'source' => 'x', 'source_sha256' => hash('sha256', 'x'),
            'status' => SubmissionStatus::Judged, 'verdict' => $verdict, 'current_attempt_no' => 1,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('0', 64),
        ]);
    }

    $this->actingAs($user)->get('/problems')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('problems/index')->has('problems', 3)
            ->where('problems.0.slug', 'heaviest-box')->where('problems.1.slug', 'two-weights')->where('problems.1.status', 'solved')
            ->where('topics', ['constructive', 'dp', 'implementation', 'math']));
    $this->actingAs($user)->get('/problems?q=гир')->assertInertia(fn (Assert $page) => $page->has('problems', 1)->where('problems.0.slug', 'two-weights'));
    $this->actingAs($user)->get('/problems?topic=dp')->assertInertia(fn (Assert $page) => $page->has('problems', 1)->where('problems.0.slug', 'equal-pans'));
    $this->actingAs($user)->get('/problems?difficulty=5')->assertInertia(fn (Assert $page) => $page->has('problems', 1));
    $this->actingAs($user)->get('/problems?status=solved')->assertInertia(fn (Assert $page) => $page->has('problems', 1));
    $this->actingAs($user)->get('/problems?status=unsolved')->assertInertia(fn (Assert $page) => $page->has('problems', 2)
        ->where('problems.0.status', 'tried'));
    // LIKE wildcards in the search are literal.
    $this->actingAs($user)->get('/problems?q=%25')->assertInertia(fn (Assert $page) => $page->has('problems', 0));
    // Someone else's solutions do not count.
    $this->actingAs(userWith())->get('/problems?status=solved')->assertInertia(fn (Assert $page) => $page->has('problems', 0));
});

it('shows a statement as sanitised html with its samples only', function (): void {
    fakeBucket();
    $this->artisan('tarazy:demo-problems', ['--only' => ['equal-pans']])->assertSuccessful();
    $v = Problem::query()->where('slug', 'equal-pans')->sole()->publishedVersion;
    $this->actingAs(userWith())->get('/problems/equal-pans')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('problems/show')
            ->where('problem.title', 'Равные чаши')
            ->where('problem.statement_html', fn (string $html) => str_contains($html, '<span class="math">w_1, \ldots, w_n</span>') && str_contains($html, '<table>'))
            ->has('samples', 2)
            ->missing('problem.checker_source')
            ->missing('problem.statement_md'));
    expect($v?->tests()->where('is_sample', false)->count())->toBe(12);
});

it('hides unpublished problems and drafts', function (): void {
    unpublish(judgeableProblem(slug: 'hidden-one'));
    $this->actingAs(userWith())->get('/problems/hidden-one')->assertNotFound();
    $this->actingAs(userWith())->get('/problems')->assertInertia(fn (Assert $page) => $page->has('problems', 0));
});

it('refuses to install demo data in production', function (): void {
    app()->detectEnvironment(fn () => 'production');
    $this->artisan('tarazy:demo-problems')->assertFailed();
    expect(Problem::query()->count())->toBe(0);
});
