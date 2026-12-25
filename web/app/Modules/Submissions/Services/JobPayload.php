<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Problems\Contracts\JudgingSpec;
use App\Modules\Submissions\Models\Submission;

/** Builds a `tarazy.judge-job/1` message (contracts/v1/judge-job.schema.json). */
final class JobPayload
{
    /** @return array<string, mixed> */
    public static function for(Submission $s, int $attemptNo, string $priority, JudgingSpec $spec): array
    {
        $validate = $s->kind === 'validation';

        return [
            'schema' => 'tarazy.judge-job/1',
            'submission_id' => $s->public_id,
            'attempt_no' => $attemptNo,
            'priority' => $priority,
            // A validation run feeds every test input to the validator; a test is valid when it exits 0.
            'kind' => $validate ? 'validate' : 'judge',
            'language' => $s->language,
            'source' => $s->source,
            'limits' => [
                'cpu_ms' => $spec->cpuMs,
                'wall_ms' => $spec->wallMs,
                'memory_kib' => $spec->memoryKib,
                'output_kib' => $spec->outputKib,
            ],
            'tests' => $spec->tests,
            // Author solutions run on every test so the author sees all failures, and IOI points need every test.
            'stop_on_first_failure' => $s->kind === 'solution' && $s->scoring === 'verdict',
            'checker' => $spec->checker,
            'enqueued_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
