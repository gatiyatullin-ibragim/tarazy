<?php

declare(strict_types=1);

namespace App\Modules\Contests\Http\Controllers;

use App\Modules\Contests\Models\Announcement;
use App\Modules\Contests\Models\Clarification;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Models\ContestParticipant;
use App\Modules\Contests\Models\ContestProblem;
use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\ContestRefused;
use App\Modules\Contests\Services\EloquentContests;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Support\Num;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What participants (and the jury) see. A contest the user may not see is a 404, and so are its problems before
 * the start for participants. Times are sent as UTC ISO strings with the server's "now": the timer never trusts the
 * client clock.
 */
final class ContestController
{
    public function __construct(private readonly EloquentContests $contests) {}

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }

    private static function userId(Request $request): int
    {
        $id = self::user($request)->getAuthIdentifier();

        return is_int($id) ? $id : abort(403);
    }

    private function visible(Request $request, string $id): Contest
    {
        $c = Contest::query()->with('problems')->where('public_id', $id)->first();
        abort_if($c === null || ! $this->contests->canView(self::user($request), $c->id), 404);

        return $c;
    }

    public static function phase(Contest $c, int $extraMinutes = 0): string
    {
        return match (true) {
            ! $c->hasStarted() => 'upcoming',
            now()->lessThan($c->ends_at->addMinutes($extraMinutes)) => 'running',
            default => 'ended',
        };
    }

    public function index(Request $request): Response
    {
        $userId = self::userId($request);
        $ids = ContestParticipant::query()->where('user_id', $userId)->pluck('contest_id');
        $rows = Contest::query()->whereIn('id', $ids)->orderByDesc('starts_at')->limit(200)->get();

        return Inertia::render('contests/index', [
            'now' => now()->toIso8601String(),
            'contests' => $rows->map(fn (Contest $c) => [
                'id' => $c->public_id,
                'title' => $c->title,
                'rules' => $c->rules,
                'starts_at' => $c->starts_at->toIso8601String(),
                'ends_at' => $c->ends_at->toIso8601String(),
                'phase' => self::phase($c),
            ])->values(),
        ]);
    }

    public function show(Request $request, string $contest, ProblemCatalog $catalog): Response
    {
        $c = $this->visible($request, $contest);
        $userId = self::userId($request);
        $jury = $this->contests->isJury(self::user($request), $c->id);
        $extra = Num::int(ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->value('extra_minutes'));
        $phase = self::phase($c, $extra);
        $showProblems = $jury || $phase !== 'upcoming';
        $titles = $showProblems ? $catalog->versionSummaries(array_values($c->problems->map(fn (ContestProblem $p): int => $p->problem_version_id)->all())) : [];
        $labels = $c->problems->mapWithKeys(fn (ContestProblem $p) => [$p->id => $p->label])->all();
        $questions = Clarification::query()->where('contest_id', $c->id)
            ->where(fn ($q) => $q->where('user_id', $userId)->orWhere('public', true))
            ->orderByDesc('id')->limit(200)->get();

        return Inertia::render('contests/show', [
            'now' => now()->toIso8601String(),
            'contest' => [
                'id' => $c->public_id,
                'title' => $c->title,
                'rules' => $c->rules,
                'starts_at' => $c->starts_at->toIso8601String(),
                'ends_at' => $c->ends_at->addMinutes($extra)->toIso8601String(),
                'extra_minutes' => $extra,
                'frozen' => $c->freeze_at !== null && $c->unfrozen_at === null && now()->greaterThanOrEqualTo($c->freeze_at),
                'phase' => $phase,
                'jury' => $jury,
            ],
            'problems' => $showProblems ? $c->problems->map(fn (ContestProblem $p) => [
                'label' => $p->label,
                'title' => $titles[$p->problem_version_id]['title'] ?? $p->label,
            ])->values() : [],
            'announcements' => Announcement::query()->where('contest_id', $c->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (Announcement $a) => ['id' => $a->id, 'body' => $a->body, 'at' => $a->created_at->toIso8601String()])->values(),
            'questions' => $questions->map(fn (Clarification $q) => [
                'id' => $q->public_id,
                'mine' => $q->user_id === $userId,
                'label' => $q->contest_problem_id === null ? null : ($labels[$q->contest_problem_id] ?? null),
                'question' => $q->question,
                'answer' => $q->answer,
                'public' => $q->public,
                'at' => $q->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function problem(Request $request, string $contest, string $label, ProblemCatalog $catalog): Response
    {
        $c = $this->visible($request, $contest);
        $p = $c->problems->firstWhere('label', $label) ?? abort(404);
        $jury = $this->contests->isJury(self::user($request), $c->id);
        abort_if(! $jury && ! $c->hasStarted(), 404);
        $statement = $catalog->statement($p->problem_version_id);
        $languages = [];
        foreach ((array) config('judge.languages') as $id => $name) {
            $languages[] = ['id' => (string) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return Inertia::render('contests/problem', [
            'contest' => ['id' => $c->public_id, 'title' => $c->title, 'rules' => $c->rules],
            'label' => $p->label,
            'labels' => $c->problems->pluck('label')->values(),
            'problem' => [...array_diff_key($statement, ['samples' => true, 'slug' => true]), 'topics' => [], 'difficulty' => 0],
            'samples' => $statement['samples'],
            'languages' => $languages,
            'submit_url' => "/contests/{$c->public_id}/problems/{$p->label}/submissions",
        ]);
    }

    public function ask(Request $request, string $contest, ContestAdmin $admin): RedirectResponse
    {
        $c = $this->visible($request, $contest);
        $data = $request->validate([
            'label' => ['nullable', 'string', 'regex:/^[A-Z][0-9]?$/'],
            'question' => ['required', 'string', 'max:2000'],
        ]);
        try {
            $admin->ask(self::userId($request), $c, $data['label'] ?? null, $data['question']);
        } catch (ContestRefused $e) {
            return back()->with('problems', [$e->key]);
        }

        return back()->with('status', 'contests.question_sent');
    }
}
