<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Problems\Contracts\JudgingSpec;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Modules\Problems\Models\ProblemVersion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final class EloquentProblemCatalog implements ProblemCatalog
{
    public function publishedId(string $slug): ?int
    {
        $id = Problem::query()->where('slug', $slug)->whereNotNull('published_version_id')->value('id');

        return is_int($id) ? $id : null;
    }

    public function judgingSpec(int $problemId): JudgingSpec
    {
        $versionId = Problem::query()->whereKey($problemId)->value('published_version_id');
        if (! is_int($versionId)) {
            throw (new ModelNotFoundException)->setModel(Problem::class, [$problemId]);
        }

        return $this->judgingSpecForVersion($versionId);
    }

    public function judgingSpecForVersion(int $versionId): JudgingSpec
    {
        $v = ProblemVersion::query()->with('tests')->findOrFail($versionId);
        $checker = ['kind' => $v->checker];
        if ($v->checker === 'float' && $v->float_epsilon !== null) {
            $checker['float_epsilon'] = $v->float_epsilon;
        }
        if ($v->checker === 'custom' && $v->checker_language !== null && $v->checker_source_sha256 !== null) {
            $checker['language'] = $v->checker_language;
            $checker['source_sha256'] = $v->checker_source_sha256;
        }

        return new JudgingSpec(
            problemId: $v->problem_id,
            versionId: $v->id,
            cpuMs: $v->cpu_ms,
            wallMs: $v->wall_ms,
            memoryKib: $v->memory_kib,
            outputKib: $v->output_kib,
            checker: $checker,
            tests: array_values($v->tests->sortBy('ordinal')->map(fn (ProblemTest $t) => [
                'ordinal' => $t->ordinal,
                'input_sha256' => $t->input_sha256,
                'answer_sha256' => $t->answer_sha256,
            ])->all()),
        );
    }

    /** Titles come from the published version, or from the latest version of a problem never published. */
    public function summaries(array $problemIds): array
    {
        $rows = DB::table('problems as p')
            ->join('problem_versions as v', function ($join): void {
                $join->on('v.problem_id', '=', 'p.id')->whereRaw('v.id = COALESCE(p.published_version_id,
                    (SELECT max(id) FROM problem_versions WHERE problem_id = p.id))');
            })
            ->whereIn('p.id', $problemIds)
            ->get(['p.id', 'p.slug', 'v.title']);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = ['slug' => (string) $r->slug, 'title' => (string) $r->title];
        }

        return $out;
    }
}
