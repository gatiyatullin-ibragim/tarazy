<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Http\Controllers;

use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Submissions\Models\PackageCheck;
use App\Modules\Submissions\Models\Submission;
use App\Modules\Submissions\Services\PackageChecks;
use App\Modules\Submissions\Services\QueueFull;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Package check and publication of a problem's draft. A problem the user does not manage, or one without a draft,
 * is a 404 (as for any other id that is not theirs).
 */
final class PackageCheckController
{
    public function __construct(private readonly ProblemAuthoring $authoring, private readonly PackageChecks $checks) {}

    public function show(Request $request, string $slug): JsonResponse
    {
        [, $versionId] = $this->draft($request, $slug);
        $check = $this->checks->latest($versionId);

        return response()->json([
            'check' => $check === null ? null : self::present($check),
            'fingerprint' => $this->authoring->packageSpec($versionId)->fingerprint,
            'lint' => $this->authoring->lint($versionId),
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        [, $versionId] = $this->draft($request, $slug);
        try {
            $result = $this->checks->start(self::user($request), $versionId, $request->ip());
        } catch (QueueFull $e) {
            abort(503, "The judges are busy ({$e->lag} submissions waiting). Try again in a minute.", ['Retry-After' => '60']);
        }
        if (is_array($result)) {
            return back()->with('problems', $result);
        }

        return back()->with('status', 'problems.check_started');
    }

    public function publish(Request $request, string $slug): RedirectResponse
    {
        [, $versionId] = $this->draft($request, $slug);
        $problems = $this->checks->publish(self::user($request), $versionId, $request->ip());
        if ($problems !== []) {
            return back()->with('problems', $problems);
        }

        return back()->with('status', 'problems.published');
    }

    /** @return array<string, mixed> */
    public static function present(PackageCheck $check): array
    {
        return [
            'id' => $check->public_id,
            'status' => $check->status,
            'fingerprint' => $check->fingerprint,
            'created_at' => $check->created_at->toIso8601String(),
            'finished_at' => $check->finished_at?->toIso8601String(),
            'items' => $check->items()->get()->map(fn (Submission $s): array => [
                'submission' => $s->public_id,
                'kind' => $s->kind,
                'role' => $s->package_role,
                'language' => $s->language,
                'expected' => $s->expected_verdict ?? 'OK',
                'status' => $s->status->value,
                'verdict' => $s->verdict?->value,
                'passed' => $s->status->isFinal() ? PackageChecks::itemPassed($s) : null,
            ])->values()->all(),
        ];
    }

    /** @return array{0: int, 1: int} */
    private function draft(Request $request, string $slug): array
    {
        $draft = $this->authoring->draftOf($slug);
        abort_if($draft === null || ! $this->authoring->canManage(self::user($request), $draft[0]), 404);

        return $draft;
    }

    private static function user(Request $request): Authenticatable
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return $user;
    }
}
