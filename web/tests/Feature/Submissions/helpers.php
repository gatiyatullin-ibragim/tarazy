<?php

declare(strict_types=1);

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemTest;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Submissions\Services\Streams;

/** A published problem with $tests hidden tests (hashes only: nothing is uploaded in these tests). */
function judgeableProblem(int $tests = 3, string $slug = 'test-problem'): Problem
{
    $p = Problem::query()->create(['slug' => $slug]);
    $v = ProblemVersion::query()->create([
        'problem_id' => $p->id, 'number' => 1, 'title' => 'Тестовая задача', 'statement_md' => 'Сложите числа.',
        'statement_html' => '<p>Сложите числа.</p>',
        'cpu_ms' => 1000, 'wall_ms' => 3000, 'memory_kib' => 262144, 'output_kib' => 1024, 'checker' => 'tokens',
    ]);
    for ($i = 1; $i <= $tests; $i++) {
        ProblemTest::query()->create([
            'version_id' => $v->id, 'ordinal' => $i,
            'input_sha256' => hash('sha256', "in{$i}"), 'answer_sha256' => hash('sha256', "out{$i}"),
            'input_bytes' => 3, 'answer_bytes' => 4, 'is_sample' => $i === 1,
        ]);
    }
    $v->update(['status' => 'published', 'published_at' => now()]);
    $p->update(['published_version_id' => $v->id]);

    return $p->refresh();
}

/** Empties the test Redis database (REDIS_STREAMS_DB=15 in phpunit.xml). */
function flushStreams(): void
{
    $client = app(Streams::class)->client();
    expect($client->getDBNum())->toBe(15);
    $client->flushDB();
}

/**
 * @param  array<string, mixed>  $override
 * @return array<string, mixed>
 */
function judgeResult(string $publicId, int $attemptNo, string $verdict = 'OK', int $tests = 3, array $override = []): array
{
    $rows = [];
    for ($i = 1; $i <= $tests; $i++) {
        $rows[] = ['ordinal' => $i, 'verdict' => $i === $tests ? $verdict : 'OK', 'cpu_ms' => 10 * $i, 'wall_ms' => 12 * $i, 'memory_kib' => 2048];
    }

    return array_merge([
        'schema' => 'tarazy.judge-result/1',
        'submission_id' => $publicId,
        'attempt_no' => $attemptNo,
        'status' => $verdict === 'IE' ? 'failed' : 'judged',
        'verdict' => $verdict,
        'tests' => $verdict === 'IE' ? [] : $rows,
        'worker_id' => 'test/slot-0',
        'finished_at' => '2026-12-25T10:00:00.000Z',
    ], $override);
}
