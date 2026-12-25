<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Http\Controllers;

use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Contracts\ContestInfo;
use App\Modules\Scoreboard\Services\Standings;
use App\Modules\Submissions\Contracts\ContestSubmissions;
use App\Modules\Submissions\Contracts\RejudgeItem;
use App\Modules\Submissions\Contracts\RejudgeRefused;
use App\Modules\Submissions\Contracts\Rejudges;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rejudge with a preview (brief §7): start → the judges rejudge in the background → the jury sees whose verdicts
 * and places would change → apply (separately confirmed) or cancel.
 */
final class RejudgeController
{
    public function __construct(
        private readonly ContestDirectory $contests,
        private readonly Rejudges $rejudges,
        private readonly ContestSubmissions $submissions,
        private readonly Standings $standings,
    ) {}

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }

    private function judged(Request $request, string $id): ContestInfo
    {
        $c = $this->contests->infoByPublicId($id);
        abort_if($c === null || ! $this->contests->isJury(self::user($request), $c->id), 404);

        return $c;
    }

    public function show(Request $request, string $contest): Response
    {
        $c = $this->judged($request, $contest);
        $batch = $this->rejudges->latest($c->id);
        $names = array_map(fn (array $p): string => $p['name'], $this->contests->participants($c->id));
        $labels = [];
        foreach ($c->problems as $p) {
            $labels[$p->problemId] = $p->label;
        }
        $details = $this->contests->problemDetails($c);
        $preview = null;
        if ($batch !== null) {
            $changes = array_values(array_filter($batch->items, fn (RejudgeItem $i): bool => $i->changes()));
            $diff = [];
            if ($batch->status === 'running') {
                $before = $this->standings->fromFacts($c, $this->submissions->facts($c->id));
                $after = [];
                foreach ($this->standings->fromFacts($c, $this->submissions->factsAfter($c->id, $batch->id)) as $row) {
                    $after[$row['uid']] = $row;
                }
                foreach ($before as $row) {
                    $new = $after[$row['uid']] ?? null;
                    $pick = fn (array $r): array => ['rank' => $r['rank'], 'solved' => $r['solved'], 'penalty' => $r['penalty'], 'score' => $r['score']];
                    if ($new !== null && $pick($row) !== $pick($new)) {
                        $diff[] = ['name' => $row['name'], 'before' => $pick($row), 'after' => $pick($new)];
                    }
                }
            }
            $preview = [
                'id' => $batch->id,
                'status' => $batch->status,
                'created_at' => $batch->createdAt->toIso8601String(),
                'total' => count($batch->items),
                'finished' => $batch->finished(),
                'ready' => $batch->ready(),
                'internal_errors' => count(array_filter($batch->items, fn (RejudgeItem $i): bool => $i->final && $i->newVerdict === 'IE')),
                'changes' => array_map(fn (RejudgeItem $i): array => [
                    'submission' => $i->submissionId,
                    'who' => $names[$i->userId] ?? '?',
                    'label' => $labels[$i->problemId] ?? '?',
                    'old' => ['verdict' => $i->oldVerdict, 'score' => $i->oldScore],
                    'new' => ['verdict' => $i->newVerdict, 'score' => $i->newScore],
                ], $changes),
                'standings' => $diff,
            ];
        }

        return Inertia::render('teach/contests/rejudge', [
            'contest' => ['id' => $c->publicId, 'title' => $c->title, 'rules' => $c->rules],
            'problems' => array_map(fn ($p): array => ['label' => $p->label, ...($details[$p->label] ?? ['title' => $p->label, 'version' => 0, 'newer_version' => false])], $c->problems),
            'batch' => $preview,
        ]);
    }

    public function start(Request $request, string $contest): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $data = $request->validate([
            'labels' => ['present', 'array', 'max:26'],
            'labels.*' => ['string', 'regex:/^[A-Z][0-9]?$/'],
            'update' => ['present', 'array', 'max:26'],
            'update.*' => ['string', 'regex:/^[A-Z][0-9]?$/'],
        ]);
        /** @var list<string> $chosen */
        $chosen = $data['labels'];
        /** @var list<string> $update */
        $update = $data['update'];
        foreach ($c->problems as $p) {
            if (in_array($p->label, $update, true) && ($chosen === [] || in_array($p->label, $chosen, true))) {
                $this->contests->repin(self::user($request), $c->id, $p->id, $request->ip());
            }
        }
        $c = $this->contests->info($c->id) ?? abort(404);
        $versions = [];
        $problemIds = [];
        foreach ($c->problems as $p) {
            $versions[$p->problemId] = $p->versionId;
            if (in_array($p->label, $chosen, true)) {
                $problemIds[] = $p->problemId;
            }
        }
        try {
            $this->rejudges->start(self::user($request), $c->id, $versions, $chosen === [] ? null : $problemIds, $request->ip());
        } catch (RejudgeRefused $e) {
            return back()->with('problems', [$e->key]);
        }

        return back()->with('status', 'rejudge.started');
    }

    public function apply(Request $request, string $contest, string $batch): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            $this->rejudges->apply(self::user($request), $c->id, $batch, $request->ip());
        } catch (RejudgeRefused $e) {
            return back()->with('problems', [$e->key]);
        }

        return back()->with('status', 'rejudge.applied');
    }

    public function cancel(Request $request, string $contest, string $batch): RedirectResponse
    {
        $c = $this->judged($request, $contest);
        try {
            $this->rejudges->cancel(self::user($request), $c->id, $batch, $request->ip());
        } catch (RejudgeRefused $e) {
            return back()->with('problems', [$e->key]);
        }

        return back()->with('status', 'rejudge.cancelled');
    }
}
