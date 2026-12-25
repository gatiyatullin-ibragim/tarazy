<?php

declare(strict_types=1);

namespace App\Modules\Problems\Http\Controllers;

use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Problems\Contracts\SolvedStatus;
use App\Modules\Problems\Models\Problem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The student catalogue: published, listed problems only. A draft, an unpublished problem or one kept for contests
 * (listed = false) is a 404 for everyone here.
 */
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
            ->where('problems.listed', true)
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

        $topics = DB::table('problems')->whereNotNull('published_version_id')->where('listed', true)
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

    public function show(Problem $problem, ProblemCatalog $catalog): Response
    {
        abort_if($problem->published_version_id === null || ! $problem->listed, 404);
        $statement = $catalog->statement($problem->published_version_id);
        $languages = [];
        foreach ((array) config('judge.languages') as $id => $name) {
            $languages[] = ['id' => (string) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return Inertia::render('problems/show', [
            'problem' => [
                ...array_diff_key($statement, ['samples' => true]),
                'topics' => $problem->topics,
                'difficulty' => $problem->difficulty,
            ],
            'samples' => $statement['samples'],
            'languages' => $languages,
            'submit_url' => "/problems/{$problem->slug}/submissions",
        ]);
    }
}
