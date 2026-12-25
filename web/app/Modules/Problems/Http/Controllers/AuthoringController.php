<?php

declare(strict_types=1);

namespace App\Modules\Problems\Http\Controllers;

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemSolution;
use App\Modules\Problems\Models\ProblemSubtask;
use App\Modules\Problems\Models\ProblemTest;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\Authoring;
use App\Modules\Problems\Services\Package\InvalidPackage;
use App\Modules\Problems\Services\Package\PackageArchive;
use App\Modules\Problems\Services\Package\PackageFormat;
use App\Modules\Problems\Services\StatementRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Teacher pages (role teacher or admin, routes.php). A problem the user does not manage is a 404, like a draft for
 * anyone else: neither confirms that the slug exists.
 */
final class AuthoringController
{
    private const SLUG = 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/';

    public function __construct(private readonly Authoring $authoring) {}

    public function index(Request $request): Response
    {
        $user = self::user($request);
        $query = Problem::query()->with(['publishedVersion:id,number,title', 'draft:id,problem_id,number,title,updated_at'])->orderByDesc('id');
        if (! $this->authoring->isAdmin($user)) {
            $query->where('author_id', $user->getAuthIdentifier());
        }

        return Inertia::render('teach/index', [
            'problems' => $query->limit(500)->get()->map(fn (Problem $p): array => [
                'slug' => $p->slug,
                'title' => $p->draft->title ?? $p->publishedVersion->title ?? $p->slug,
                'published_version' => $p->publishedVersion?->number,
                'draft_version' => $p->draft?->number,
                'updated_at' => $p->draft?->updated_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:64', self::SLUG, Rule::unique('problems', 'slug')],
            'title' => ['required', 'string', 'max:200'],
        ]);
        $this->authoring->create(self::user($request), $data['slug'], trim($data['title']), $request->ip());

        return redirect()->route('teach.problems.edit', $data['slug']);
    }

    public function import(Request $request, PackageFormat $format): RedirectResponse
    {
        $request->validate(['package' => ['required', 'file', 'max:65536']]);
        $file = $request->file('package');
        if (! $file instanceof UploadedFile) {
            abort(422);
        }
        try {
            $package = $format->parse(PackageArchive::read((string) $file->getRealPath()));
            $version = $this->authoring->import($package, self::user($request), $request->ip());
        } catch (InvalidPackage $e) {
            return back()->with('problems', $e->problems);
        } catch (AuthorizationException) {
            return back()->with('problems', ['problems.import.slug_taken']);
        }

        return redirect()->route('teach.problems.edit', $version->problem->slug);
    }

    public function edit(Request $request, string $slug): Response
    {
        $problem = $this->managed($request, $slug);
        $version = $problem->draft ?? $problem->publishedVersion;
        if ($version === null) {
            abort(404);
        }
        $languages = [];
        foreach ((array) config('judge.languages') as $id => $name) {
            $languages[] = ['id' => (string) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return Inertia::render('teach/edit', [
            'problem' => [
                'slug' => $problem->slug,
                'public_id' => $problem->public_id,
                'topics' => $problem->topics,
                'difficulty' => $problem->difficulty,
                'listed' => $problem->listed,
                'published_version' => $problem->publishedVersion?->number,
            ],
            'version' => [
                'number' => $version->number,
                'is_draft' => $version->isDraft(),
                'title' => $version->title,
                'statement_md' => $version->statement_md,
                'statement_html' => $version->statement_html,
                'cpu_ms' => $version->cpu_ms,
                'wall_ms' => $version->wall_ms,
                'memory_kib' => $version->memory_kib,
                'output_kib' => $version->output_kib,
                'checker' => $version->checker,
                'float_epsilon' => $version->float_epsilon,
                'checker_source' => $version->checker_source,
                'validator_language' => $version->validator_language,
                'validator_source' => $version->validator_source,
                'tests' => $version->tests->map(fn (ProblemTest $t): array => [
                    'ordinal' => $t->ordinal, 'input_bytes' => $t->input_bytes, 'answer_bytes' => $t->answer_bytes,
                    'is_sample' => $t->is_sample, 'input_sha256' => $t->input_sha256,
                ])->values(),
                'subtasks' => $version->subtasks->map(fn (ProblemSubtask $s): array => [
                    'number' => $s->number, 'title' => $s->title, 'points' => $s->points, 'tests' => self::ranges($s->tests),
                ])->values(),
                'solutions' => $version->solutions->map(fn (ProblemSolution $s): array => [
                    'name' => $s->name, 'language' => $s->language, 'expected' => $s->expected, 'source' => $s->source,
                ])->values(),
                'lint' => $version->isDraft() ? $this->authoring->lint($version->id) : [],
            ],
            'languages' => $languages,
        ]);
    }

    public function newDraft(Request $request, string $slug): RedirectResponse
    {
        $this->authoring->draft($this->managed($request, $slug), self::user($request), $request->ip());

        return redirect()->route('teach.problems.edit', $slug);
    }

    public function discard(Request $request, string $slug): RedirectResponse
    {
        $this->authoring->discardDraft($this->draft($request, $slug), self::user($request), $request->ip());

        return redirect()->route('teach.problems.edit', $slug);
    }

    public function update(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'statement_md' => ['required', 'string', 'max:'.PackageFormat::MAX_STATEMENT_BYTES],
            'cpu_ms' => ['required', 'integer', 'between:100,20000'],
            'wall_ms' => ['required', 'integer', 'between:100,60000', 'gte:cpu_ms'],
            'memory_kib' => ['required', 'integer', 'between:16384,2097152'],
            'output_kib' => ['required', 'integer', 'between:1,262144'],
            'checker' => ['required', Rule::in(['exact', 'tokens', 'float', 'custom'])],
            'float_epsilon' => ['nullable', 'required_if:checker,float', 'numeric', 'gt:0', 'max:1'],
            'checker_source' => ['nullable', 'required_if:checker,custom', 'string', 'max:'.PackageFormat::MAX_SOURCE_BYTES],
            'validator_language' => ['nullable', 'required_with:validator_source', Rule::in(array_keys((array) config('judge.languages')))],
            'validator_source' => ['nullable', 'string', 'max:'.PackageFormat::MAX_SOURCE_BYTES],
        ]);
        $this->authoring->update($version, [
            'title' => trim((string) $data['title']),
            'statement_md' => (string) $data['statement_md'],
            'cpu_ms' => (int) $data['cpu_ms'],
            'wall_ms' => (int) $data['wall_ms'],
            'memory_kib' => (int) $data['memory_kib'],
            'output_kib' => (int) $data['output_kib'],
            'checker' => (string) $data['checker'],
            'float_epsilon' => isset($data['float_epsilon']) ? (float) $data['float_epsilon'] : null,
            'checker_source' => isset($data['checker_source']) ? (string) $data['checker_source'] : null,
            'validator_language' => isset($data['validator_language']) ? (string) $data['validator_language'] : null,
            'validator_source' => isset($data['validator_source']) ? (string) $data['validator_source'] : null,
        ], self::user($request), $request->ip());

        return back()->with('status', 'problems.saved');
    }

    public function catalogue(Request $request, string $slug): RedirectResponse
    {
        $problem = $this->managed($request, $slug);
        $data = $request->validate([
            'topics' => ['present', 'array', 'max:8'],
            'topics.*' => ['string', 'max:32', self::SLUG, 'distinct'],
            'difficulty' => ['required', 'integer', 'between:1,5'],
            'listed' => ['sometimes', 'boolean'],
        ]);
        /** @var list<string> $topics */
        $topics = array_values($data['topics']);
        $this->authoring->updateCatalogue($problem, $topics, (int) $data['difficulty'], self::user($request), $request->ip(), $request->has('listed') ? $request->boolean('listed') : null);

        return back()->with('status', 'problems.saved');
    }

    /** Replaces all tests with the NN.in / NN.ans files of a zip (a whole package's tests/ folder also works). */
    public function uploadTests(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $request->validate(['tests' => ['required', 'file', 'max:65536']]);
        $file = $request->file('tests');
        if (! $file instanceof UploadedFile) {
            abort(422);
        }
        try {
            $files = PackageArchive::read((string) $file->getRealPath());
            $tests = self::testsFrom($files);
        } catch (InvalidPackage $e) {
            return back()->with('problems', $e->problems);
        }
        $samples = $version->tests()->where('is_sample', true)->pluck('ordinal')->all();
        foreach ($tests as $i => &$t) {
            $t['sample'] = in_array($i + 1, $samples === [] ? [1] : $samples, true);
        }
        unset($t);
        $this->authoring->replaceTests($version, $tests, self::user($request), $request->ip());

        return back()->with('status', 'problems.tests_saved');
    }

    public function addTest(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $data = $request->validate([
            'input' => ['present', 'nullable', 'string', 'max:1048576'],
            'answer' => ['present', 'nullable', 'string', 'max:1048576'],
            'sample' => ['boolean'],
        ]);
        $this->authoring->appendTest($version, self::lf((string) ($data['input'] ?? '')), self::lf((string) ($data['answer'] ?? '')), (bool) ($data['sample'] ?? false), self::user($request), $request->ip());

        return back()->with('status', 'problems.tests_saved');
    }

    public function samples(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $data = $request->validate(['samples' => ['present', 'array', 'max:10'], 'samples.*' => ['integer', 'min:1', 'distinct']]);
        /** @var list<int> $samples */
        $samples = array_values(array_map(intval(...), $data['samples']));
        $this->authoring->setSamples($version, $samples, self::user($request), $request->ip());

        return back()->with('status', 'problems.saved');
    }

    public function subtasks(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $data = $request->validate([
            'subtasks' => ['present', 'array', 'max:50'],
            'subtasks.*.title' => ['nullable', 'string', 'max:200'],
            'subtasks.*.points' => ['required', 'integer', 'between:0,100'],
            'subtasks.*.tests' => ['required', 'string', 'regex:/^[0-9]+(-[0-9]+)?(,[0-9]+(-[0-9]+)?)*$/'],
        ]);
        $n = $version->tests()->count();
        $subtasks = [];
        /** @var list<array{title?: string|null, points: int, tests: string}> $rows */
        $rows = $data['subtasks'];
        foreach ($rows as $i => $s) {
            $tests = self::expand($s['tests'], $n);
            if ($tests === null) {
                return back()->withErrors(["subtasks.{$i}.tests" => 'problems.subtasks.range']);
            }
            $subtasks[] = ['title' => trim((string) ($s['title'] ?? '')), 'points' => (int) $s['points'], 'tests' => $tests];
        }
        $this->authoring->setSubtasks($version, $subtasks, self::user($request), $request->ip());

        return back()->with('status', 'problems.saved');
    }

    public function saveSolution(Request $request, string $slug): RedirectResponse
    {
        $version = $this->draft($request, $slug);
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/'],
            'language' => ['required', Rule::in(array_keys((array) config('judge.languages')))],
            'source' => ['required', 'string', 'max:'.PackageFormat::MAX_SOURCE_BYTES],
            'expected' => ['required', Rule::in(['OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'FAIL'])],
        ]);
        $this->authoring->saveSolution($version, (string) $data['name'], (string) $data['language'], (string) $data['source'], (string) $data['expected'], self::user($request), $request->ip());

        return back()->with('status', 'problems.saved');
    }

    public function deleteSolution(Request $request, string $slug, string $name): RedirectResponse
    {
        $this->authoring->deleteSolution($this->draft($request, $slug), $name, self::user($request), $request->ip());

        return back()->with('status', 'problems.saved');
    }

    public function preview(Request $request, StatementRenderer $renderer): JsonResponse
    {
        $data = $request->validate(['markdown' => ['present', 'nullable', 'string', 'max:'.PackageFormat::MAX_STATEMENT_BYTES]]);

        return response()->json(['html' => $renderer->render((string) ($data['markdown'] ?? ''))]);
    }

    /**
     * @param  array<string, string>  $files
     * @return list<array{input: string, answer: string, sample: bool}>
     */
    private static function testsFrom(array $files): array
    {
        $found = [];
        foreach ($files as $path => $bytes) {
            if (preg_match('#^(?:tests/)?(\d{1,4})\.(in|ans)$#', $path, $m) !== 1) {
                throw InvalidPackage::because("unexpected file {$path} (expected NN.in and NN.ans)");
            }
            $found[(int) $m[1]][$m[2]] = $bytes;
        }
        ksort($found);
        $tests = [];
        $expected = 1;
        foreach ($found as $no => $pair) {
            if ($no !== $expected++ || ! isset($pair['in'], $pair['ans'])) {
                throw InvalidPackage::because("test {$no}: tests are numbered 1…n without gaps, each with .in and .ans");
            }
            $tests[] = ['input' => $pair['in'], 'answer' => $pair['ans'], 'sample' => false];
        }
        if ($tests === [] || count($tests) > PackageFormat::MAX_TESTS) {
            throw InvalidPackage::because('1…'.PackageFormat::MAX_TESTS.' tests are expected');
        }

        return $tests;
    }

    /** @return list<int>|null */
    private static function expand(string $ranges, int $n): ?array
    {
        $out = [];
        foreach (explode(',', $ranges) as $range) {
            $parts = explode('-', $range, 2);
            $from = (int) $parts[0];
            $to = (int) ($parts[1] ?? $parts[0]);
            if ($from < 1 || $to > $n || $from > $to) {
                return null;
            }
            for ($t = $from; $t <= $to; $t++) {
                $out[$t] = $t;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** @param  list<int>  $tests */
    private static function ranges(array $tests): string
    {
        $parts = [];
        $start = $prev = null;
        foreach ($tests as $t) {
            if ($prev !== null && $t === $prev + 1) {
                $prev = $t;

                continue;
            }
            if ($start !== null) {
                $parts[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
            }
            $start = $prev = $t;
        }
        if ($start !== null) {
            $parts[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
        }

        return implode(',', $parts);
    }

    /** Text areas send CRLF; tests are stored with LF and a final newline. */
    private static function lf(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);

        return $text === '' || str_ends_with($text, "\n") ? $text : $text."\n";
    }

    private function managed(Request $request, string $slug): Problem
    {
        $problem = Problem::query()->with(['draft', 'publishedVersion'])->where('slug', $slug)->first();
        abort_if($problem === null || ! $this->authoring->canManage(self::user($request), $problem->id), 404);

        return $problem;
    }

    private function draft(Request $request, string $slug): ProblemVersion
    {
        $draft = $this->managed($request, $slug)->draft;
        abort_if($draft === null, 409, 'This version is published. Create a new version to change it.');

        return $draft;
    }

    private static function user(Request $request): Authenticatable
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return $user;
    }
}
