<?php

declare(strict_types=1);

namespace App\Modules\Problems\Http\Controllers;

use App\Modules\Problems\Contracts\SolvedStatus;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Support\ObjectStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The student catalogue: published problems only. A draft or an unpublished problem is a 404 for everyone here. */
final class ProblemController
{
    public function index(Request $request, SolvedStatus $solved): Response
    {
        $q = trim((string) $request->string('q'));
        $topic = (string) $request->string('topic');
        $difficulty = $request->integer('difficulty');
        $status = (string) $request->string('status');

        $query = Problem::query()->join('problem_versions as v', 'v.id', '=', 'problems.published_version_id')
            ->orderBy('problems.difficulty')->orderBy('problems.id')
            ->select(['problems.id', 'problems.slug', 'problems.topics', 'problems.difficulty', 'v.title', 'v.cpu_ms', 'v.memory_kib']);
        if ($q !== '') {
            $like = '%'.addcslashes(mb_substr($q, 0, 100), '%_\\').'%';
            $query->where(fn ($w) => $w->where('v.title', 'ilike', $like)->orWhere('problems.slug', 'ilike', $like));
        }
        if ($topic !== '') {
            $query->whereRaw('? = ANY (problems.topics)', [$topic]);
        }
        if ($difficulty >= 1 && $difficulty <= 5) {
            $query->where('problems.difficulty', $difficulty);
        }
        $rows = $query->limit(1000)->get();
        $userId = $request->user()?->getAuthIdentifier();
        $statuses = is_int($userId) ? $solved->statuses($userId, array_values($rows->map(fn (Problem $p): int => $p->id)->all())) : [];
        $problems = $rows->map(fn (Problem $p): array => [
            'slug' => $p->slug,
            'title' => self::str($p->getAttribute('title')),
            'topics' => $p->topics,
            'difficulty' => $p->difficulty,
            'cpu_ms' => self::int($p->getAttribute('cpu_ms')),
            'memory_kib' => self::int($p->getAttribute('memory_kib')),
            'status' => $statuses[$p->id] ?? null,
        ])->filter(fn (array $p): bool => match ($status) {
            'solved' => $p['status'] === 'solved',
            'unsolved' => $p['status'] !== 'solved',
            default => true,
        })->values();

        $topics = DB::table('problems')->whereNotNull('published_version_id')
            ->selectRaw('DISTINCT unnest(topics) AS topic')->orderBy('topic')->pluck('topic');

        return Inertia::render('problems/index', [
            'problems' => $problems,
            'topics' => $topics,
            'filters' => ['q' => $q, 'topic' => $topic, 'difficulty' => $difficulty ?: null, 'status' => $status],
        ]);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function int(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    public function show(Problem $problem, ObjectStore $store): Response
    {
        $version = $problem->publishedVersion;
        abort_if($version === null, 404);
        $samples = $version->tests()->where('is_sample', true)->get()->map(fn (ProblemTest $t) => [
            'ordinal' => $t->ordinal,
            // Immutable by hash: cached forever. Only samples are ever shown; hidden tests never leave storage.
            'input' => Cache::rememberForever("sample:{$t->input_sha256}", fn () => $store->get($t->input_sha256)),
            'answer' => Cache::rememberForever("sample:{$t->answer_sha256}", fn () => $store->get($t->answer_sha256)),
        ]);
        $languages = [];
        foreach ((array) config('judge.languages') as $id => $name) {
            $languages[] = ['id' => (string) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return Inertia::render('problems/show', [
            'problem' => [
                'slug' => $problem->slug,
                'title' => $version->title,
                'version' => $version->number,
                // Sanitised on save (StatementRenderer); formulas are rendered in the browser.
                'statement_html' => $version->statement_html,
                'cpu_ms' => $version->cpu_ms,
                'memory_kib' => $version->memory_kib,
                'checker' => $version->checker,
                'topics' => $problem->topics,
                'difficulty' => $problem->difficulty,
            ],
            'samples' => $samples,
            'languages' => $languages,
        ]);
    }
}
