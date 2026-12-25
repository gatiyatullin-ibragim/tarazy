<?php

declare(strict_types=1);

namespace App\Modules\Problems\Http\Controllers;

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Support\ObjectStore;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

final class ProblemController
{
    public function index(): Response
    {
        $problems = Problem::query()->where('is_published', true)->orderBy('id')
            ->get(['slug', 'title', 'cpu_ms', 'memory_kib'])
            ->map(fn (Problem $p) => [
                'slug' => $p->slug, 'title' => $p->title, 'cpu_ms' => $p->cpu_ms, 'memory_kib' => $p->memory_kib,
            ]);

        return Inertia::render('problems/index', ['problems' => $problems]);
    }

    public function show(Problem $problem, ObjectStore $store): Response
    {
        abort_unless($problem->is_published, 404);
        $samples = $problem->tests()->where('is_sample', true)->get()->map(fn (ProblemTest $t) => [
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
                'title' => $problem->title,
                'statement' => $problem->statement,
                'cpu_ms' => $problem->cpu_ms,
                'memory_kib' => $problem->memory_kib,
                'checker' => $problem->checker,
            ],
            'samples' => $samples,
            'languages' => $languages,
        ]);
    }
}
