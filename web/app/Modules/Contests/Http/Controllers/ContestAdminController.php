<?php

declare(strict_types=1);

namespace App\Modules\Contests\Http\Controllers;

use App\Modules\Contests\Models\Announcement;
use App\Modules\Contests\Models\Clarification;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Models\ContestProblem;
use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\ContestRefused;
use App\Modules\Contests\Services\EloquentContests;
use App\Modules\Groups\Contracts\GroupDirectory;
use App\Modules\Problems\Contracts\ProblemCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The jury's pages. A contest the user does not judge is a 404 (administrators judge every contest). */
final class ContestAdminController
{
    public function __construct(private readonly ContestAdmin $admin, private readonly EloquentContests $contests) {}

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }

    private function judged(Request $request, string $id): Contest
    {
        return $this->admin->find(self::user($request), $id) ?? abort(404);
    }

    /** @param callable(): mixed $action an action may return its own redirect; anything else means "back, with the status" */
    private static function attempt(callable $action, string $status = 'contests.saved'): RedirectResponse
    {
        try {
            $done = $action();

            return $done instanceof RedirectResponse ? $done : back()->with('status', $status);
        } catch (ContestRefused $e) {
            return back()->with('problems', [$e->key]);
        }
    }

    /**
     * @return array{title: string, rules: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable,
     *     freeze_at: ?CarbonImmutable, penalty_minutes: int, penalize_ce: bool}
     */
    private static function settings(Request $request): array
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'rules' => ['required', 'in:icpc,ioi'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'freeze_at' => ['nullable', 'date'],
            'penalty_minutes' => ['required', 'integer', 'between:0,120'],
            'penalize_ce' => ['required', 'boolean'],
        ]);

        // Whole seconds: the scoreboard counts seconds from the start.
        $time = fn (string $v): CarbonImmutable => CarbonImmutable::parse($v)->utc()->startOfSecond();

        return [
            'title' => $d['title'],
            'rules' => $d['rules'],
            'starts_at' => $time($d['starts_at']),
            'ends_at' => $time($d['ends_at']),
            'freeze_at' => isset($d['freeze_at']) ? $time($d['freeze_at']) : null,
            'penalty_minutes' => (int) $d['penalty_minutes'],
            'penalize_ce' => (bool) $d['penalize_ce'],
        ];
    }

    public function index(Request $request): Response
    {
        $rows = $this->admin->judgedBy(self::user($request))->orderByDesc('starts_at')->limit(200)->get();

        return Inertia::render('teach/contests/index', [
            'now' => now()->toIso8601String(),
            'contests' => $rows->map(fn (Contest $c) => [
                'id' => $c->public_id,
                'title' => $c->title,
                'rules' => $c->rules,
                'starts_at' => $c->starts_at->toIso8601String(),
                'ends_at' => $c->ends_at->toIso8601String(),
                'phase' => ContestController::phase($c),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            $c = $this->admin->create(self::user($request), self::settings($request), $request->ip());
        } catch (ContestRefused $e) {
            return back()->with('problems', [$e->key])->withInput();
        }

        return redirect()->route('teach.contests.edit', $c->public_id)->with('status', 'contests.created');
    }

    public function edit(Request $request, string $contest, ProblemCatalog $catalog, GroupDirectory $groups): Response
    {
        $c = $this->judged($request, $contest);
        $versions = $catalog->versionSummaries(array_values($c->problems->map(fn (ContestProblem $p): int => $p->problem_version_id)->all()));
        $participants = $this->contests->participants($c->id);
        uasort($participants, fn (array $a, array $b): int => [$a['name'], $a['email']] <=> [$b['name'], $b['email']]);
        $names = array_map(fn (array $p): string => $p['name'], $participants);
        $labels = $c->problems->mapWithKeys(fn (ContestProblem $p) => [$p->id => $p->label])->all();
        $people = [];
        foreach ($participants as $id => $p) {
            $people[] = ['key' => $id, 'name' => $p['name'], 'email' => $p['email'], 'extra_minutes' => $p['extra_minutes']];
        }

        return Inertia::render('teach/contests/edit', [
            'now' => now()->toIso8601String(),
            'contest' => [
                'id' => $c->public_id,
                'title' => $c->title,
                'rules' => $c->rules,
                'starts_at' => $c->starts_at->toIso8601String(),
                'ends_at' => $c->ends_at->toIso8601String(),
                'freeze_at' => $c->freeze_at?->toIso8601String(),
                'unfrozen_at' => $c->unfrozen_at?->toIso8601String(),
                'penalty_minutes' => $c->penalty_minutes,
                'penalize_ce' => $c->penalize_ce,
                'phase' => ContestController::phase($c),
                'started' => $c->hasStarted(),
            ],
            'problems' => $c->problems->map(function (ContestProblem $p) use ($versions, $catalog) {
                $latest = $catalog->judgingSpec($p->problem_id)->versionId;

                return [
                    'label' => $p->label,
                    'slug' => $versions[$p->problem_version_id]['slug'] ?? '',
                    'title' => $versions[$p->problem_version_id]['title'] ?? '',
                    'version' => $versions[$p->problem_version_id]['version'] ?? 0,
                    'listed' => $versions[$p->problem_version_id]['listed'] ?? true,
                    'newer_version' => $latest !== $p->problem_version_id,
                ];
            })->values(),
            'participants' => $people,
            'groups' => $groups->usableBy(self::user($request)),
            'announcements' => Announcement::query()->where('contest_id', $c->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (Announcement $a) => ['id' => $a->id, 'body' => $a->body, 'at' => $a->created_at->toIso8601String()])->values(),
            'questions' => Clarification::query()->where('contest_id', $c->id)->orderByRaw('answer IS NOT NULL')->orderByDesc('id')->limit(300)->get()
                ->map(fn (Clarification $q) => [
                    'id' => $q->public_id,
                    'from' => $names[$q->user_id] ?? '?',
                    'label' => $q->contest_problem_id === null ? null : ($labels[$q->contest_problem_id] ?? null),
                    'question' => $q->question,
                    'answer' => $q->answer,
                    'public' => $q->public,
                    'at' => $q->created_at->toIso8601String(),
                ])->values(),
        ]);
    }

    public function update(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->update(self::user($request), $c, self::settings($request), $request->ip()));
    }

    public function freeze(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->freezeNow(self::user($request), $c, $request->ip()), 'contests.frozen_now');
    }

    public function unfreeze(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->unfreeze(self::user($request), $c, $request->ip()), 'contests.unfrozen');
    }

    public function end(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->endNow(self::user($request), $c, $request->ip()), 'contests.ended');
    }

    public function addProblem(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['slug' => ['required', 'string', 'max:64']]);

        return self::attempt(fn () => $this->admin->addProblem(self::user($request), $c, trim($data['slug']), $request->ip()));
    }

    public function removeProblem(Request $request, string $contest, string $label): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->removeProblem(self::user($request), $c, $label, $request->ip()));
    }

    public function addGroup(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['group' => ['required', 'string', 'size:26']]);

        return self::attempt(function () use ($request, $c, $data): RedirectResponse {
            $n = $this->admin->addGroup(self::user($request), $c, $data['group'], $request->ip());

            return back()->with('status', $n > 0 ? 'contests.participants_added' : 'contests.nobody_new');
        });
    }

    public function addEmails(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['emails' => ['required', 'string', 'max:100000']]);
        $emails = preg_split('/[\s,;]+/u', $data['emails'], -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return self::attempt(function () use ($request, $c, $emails): RedirectResponse {
            $r = $this->admin->addEmails(self::user($request), $c, array_slice($emails, 0, ContestAdmin::MAX_PARTICIPANTS), $request->ip());
            $back = back()->with('status', $r['added'] > 0 ? 'contests.participants_added' : 'contests.nobody_new');

            return $r['unknown'] === [] ? $back : $back->with('problems', ['groups.unknown_emails', ...array_slice($r['unknown'], 0, 50)]);
        });
    }

    public function removeParticipant(Request $request, string $contest, int $user): RedirectResponse
    {
        $c = $this->judged($request, $contest);

        return self::attempt(fn () => $this->admin->removeParticipant(self::user($request), $c, $user, $request->ip()));
    }

    public function extra(Request $request, string $contest, int $user): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['minutes' => ['required', 'integer', 'between:0,1440']]);

        return self::attempt(fn () => $this->admin->setExtraMinutes(self::user($request), $c, $user, (int) $data['minutes'], $request->ip()));
    }

    public function announce(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        return self::attempt(fn () => $this->admin->announce(self::user($request), $c, $data['body'], $request->ip()), 'contests.announced');
    }

    public function answer(Request $request, string $contest, string $question): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate(['answer' => ['required', 'string', 'max:2000'], 'public' => ['required', 'boolean']]);

        return self::attempt(fn () => $this->admin->answer(self::user($request), $c, $question, $data['answer'], (bool) $data['public'], $request->ip()), 'contests.answered');
    }
}
