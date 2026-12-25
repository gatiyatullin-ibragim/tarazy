<?php

declare(strict_types=1);

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/** An in-memory S3 bucket behind Http::fake: PUT stores, HEAD/GET read; requests must be signed. */
function fakeBucket(): ArrayObject
{
    $objects = new ArrayObject;
    Http::fake(function (Request $request) use ($objects) {
        expect($request->header('Authorization')[0] ?? '')->toStartWith('AWS4-HMAC-SHA256 Credential=');
        $key = basename(parse_url($request->url(), PHP_URL_PATH) ?: '');

        return match ($request->method()) {
            'PUT' => (function () use ($objects, $key, $request) {
                $objects[$key] = $request->body();

                return Http::response('', 200);
            })(),
            'HEAD' => Http::response('', isset($objects[$key]) ? 200 : 404),
            'GET' => isset($objects[$key]) ? Http::response($objects[$key], 200) : Http::response('', 404),
            default => Http::response('', 405),
        };
    });

    return $objects;
}

it('installs the demo problems with content-addressed tests, idempotently', function (): void {
    $bucket = fakeBucket();
    $this->artisan('tarazy:demo-problems')->assertSuccessful();

    expect(Problem::query()->orderBy('id')->pluck('slug')->all())->toBe(['two-weights', 'balance-point', 'average-load']);
    foreach (ProblemTest::query()->get() as $t) {
        expect(hash('sha256', $bucket[$t->input_sha256]))->toBe($t->input_sha256)
            ->and(strlen($bucket[$t->answer_sha256]))->toBe($t->answer_bytes);
    }
    $before = ProblemTest::query()->orderBy('id')->get(['problem_id', 'ordinal', 'input_sha256'])->toArray();
    $objects = count($bucket);

    // Same seeds, same tests, same hashes: a second run changes nothing in storage.
    $this->artisan('tarazy:demo-problems')->assertSuccessful();
    expect(count($bucket))->toBe($objects);
    expect(array_map(fn ($r) => $r['input_sha256'], ProblemTest::query()->orderBy('id')->get(['input_sha256'])->toArray()))
        ->toBe(array_map(fn ($r) => $r['input_sha256'], $before));
});

it('shows the catalogue and a statement with its samples only', function (): void {
    fakeBucket();
    $this->artisan('tarazy:demo-problems')->assertSuccessful();
    $user = userWith();

    $this->actingAs($user)->get('/problems')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('problems/index')->has('problems', 3));

    $samples = ProblemTest::query()->where('problem_id', Problem::query()->where('slug', 'two-weights')->value('id'))->where('is_sample', true)->count();
    $this->actingAs($user)->get('/problems/two-weights')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('problems/show')
            ->where('problem.title', 'Две гири')
            ->has('samples', $samples)
            ->has('languages', 2));
});

it('hides unpublished problems', function (): void {
    judgeableProblem(slug: 'hidden-one')->forceFill(['is_published' => false])->save();
    $this->actingAs(userWith())->get('/problems/hidden-one')->assertNotFound();
    $this->actingAs(userWith())->get('/problems')->assertInertia(fn (Assert $page) => $page->has('problems', 0));
});

it('refuses to install demo data in production', function (): void {
    app()->detectEnvironment(fn () => 'production');
    $this->artisan('tarazy:demo-problems')->assertFailed();
    expect(Problem::query()->count())->toBe(0);
});
