<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Problems\Contracts\JudgingSpec;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;

final class EloquentProblemCatalog implements ProblemCatalog
{
    public function publishedId(string $slug): ?int
    {
        $id = Problem::query()->where('slug', $slug)->where('is_published', true)->value('id');

        return is_int($id) ? $id : null;
    }

    public function judgingSpec(int $problemId): JudgingSpec
    {
        $p = Problem::query()->with('tests')->findOrFail($problemId);
        $checker = ['kind' => $p->checker];
        if ($p->checker === 'float' && $p->float_epsilon !== null) {
            $checker['float_epsilon'] = $p->float_epsilon;
        }

        return new JudgingSpec(
            problemId: $p->id,
            cpuMs: $p->cpu_ms,
            wallMs: $p->wall_ms,
            memoryKib: $p->memory_kib,
            outputKib: $p->output_kib,
            checker: $checker,
            tests: array_values($p->tests->sortBy('ordinal')->map(fn (ProblemTest $t) => [
                'ordinal' => $t->ordinal,
                'input_sha256' => $t->input_sha256,
                'answer_sha256' => $t->answer_sha256,
            ])->all()),
        );
    }

    public function summaries(array $problemIds): array
    {
        $out = [];
        foreach (Problem::query()->whereIn('id', $problemIds)->get(['id', 'slug', 'title']) as $p) {
            $out[$p->id] = ['slug' => $p->slug, 'title' => $p->title];
        }

        return $out;
    }
}
