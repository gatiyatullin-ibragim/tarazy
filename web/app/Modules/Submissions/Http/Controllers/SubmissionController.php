<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Http\Controllers;

use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Models\TestResult;
use App\Modules\Submissions\Services\IdempotencyConflict;
use App\Modules\Submissions\Services\QueueFull;
use App\Modules\Submissions\Services\SubmissionIntake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class SubmissionController
{
    private static function userId(Request $request): int
    {
        $id = $request->user()?->getAuthIdentifier();
        abort_unless(is_int($id), 403);

        return $id;
    }

    private static function languageName(string $id): string
    {
        $languages = config('judge.languages');
        $name = is_array($languages) ? ($languages[$id] ?? null) : null;

        return is_string($name) ? $name : $id;
    }

    public function store(Request $request, string $problem, ProblemCatalog $problems, SubmissionIntake $intake): RedirectResponse
    {
        $problemId = $problems->publishedId($problem);
        abort_if($problemId === null, 404);
        $key = (string) $request->header('Idempotency-Key', '');
        $data = $request->validate([
            'language' => ['required', 'string', Rule::in(array_keys((array) config('judge.languages')))],
            'source' => ['required', 'string', 'max:65536'],
        ]);
        abort_unless(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) === 1, 400, 'Idempotency-Key header (UUID) is required');
        // Byte limit of the contract (the validator above counts characters).
        abort_if(strlen($data['source']) > 65536, 422, 'source is larger than 64 KiB');

        try {
            $intake->assertCapacity('practice');
            [$submission] = $intake->submit(self::userId($request), $problemId, $data['language'], $data['source'], strtolower($key));
        } catch (IdempotencyConflict) {
            abort(409, 'Idempotency-Key reused with a different submission');
        } catch (QueueFull $e) {
            abort(503, "The judges are busy ({$e->lag} submissions waiting). Try again in a minute.", ['Retry-After' => '60']);
        }

        return redirect()->route('submissions.show', $submission->public_id);
    }

    public function index(Request $request, ProblemCatalog $problems): Response
    {
        $rows = Submission::query()->where('user_id', self::userId($request))->where('kind', 'solution')
            ->orderByDesc('id')->limit(100)
            ->get(['id', 'public_id', 'problem_id', 'language', 'status', 'verdict', 'created_at']);
        $titles = $problems->summaries(array_values(array_unique($rows->map(fn (Submission $s): int => $s->problem_id)->all())));

        return Inertia::render('submissions/index', [
            'submissions' => $rows->map(fn (Submission $s) => [
                'id' => $s->public_id,
                'problem' => $titles[$s->problem_id] ?? null,
                'language' => $s->language,
                'status' => $s->status->value,
                'verdict' => $s->verdict?->value,
                'created_at' => $s->created_at->toIso8601String(),
            ]),
        ]);
    }

    public function show(Request $request, Submission $submission, ProblemCatalog $problems, SubmissionIntake $intake): Response
    {
        // Someone else's submission does not exist for this user (no 403 that would confirm the id).
        abort_unless($submission->user_id === self::userId($request), 404);
        $attempt = $submission->currentAttempt();
        $spec = $problems->judgingSpecForVersion($submission->problem_version_id);
        $problem = $problems->summaries([$submission->problem_id])[$submission->problem_id] ?? null;

        return Inertia::render('submissions/show', [
            'submission' => [
                'id' => $submission->public_id,
                'problem' => $problem,
                'language' => $submission->language,
                'language_name' => self::languageName($submission->language),
                'source' => $submission->source,
                'status' => $submission->status->value,
                'verdict' => $submission->verdict?->value,
                'attempt_no' => $submission->current_attempt_no,
                'created_at' => $submission->created_at->toIso8601String(),
                'finished_at' => $attempt?->finished_at?->toIso8601String(),
                'compile_log' => $attempt?->compile_log,
                // Platform details stay in the logs; the author only learns that it was our fault.
                'queue_position' => $intake->queuePosition($submission),
                'limits' => ['cpu_ms' => $spec->cpuMs, 'memory_kib' => $spec->memoryKib],
                'tests_total' => count($spec->tests),
                'tests' => $attempt === null ? [] : $attempt->results->map(fn (TestResult $t) => [
                    'ordinal' => $t->ordinal,
                    'verdict' => $t->verdict,
                    'cpu_ms' => $t->cpu_ms,
                    'wall_ms' => $t->wall_ms,
                    'memory_kib' => $t->memory_kib,
                ])->values(),
            ],
        ]);
    }
}
