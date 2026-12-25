<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Http\Controllers;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Contracts\ContestInfo;
use App\Modules\Scoreboard\Services\Csv;
use App\Modules\Scoreboard\Services\Standings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The scoreboard as a page, as JSON (/api/v1) and as CSV for the jury. All of them read Standings::forViewer(). */
final class ScoreboardController
{
    public function __construct(private readonly ContestDirectory $contests, private readonly Standings $standings) {}

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }

    private function visible(Request $request, string $id): ContestInfo
    {
        $c = $this->contests->infoByPublicId($id);
        abort_if($c === null || ! $this->contests->canView(self::user($request), $c->id), 404);

        return $c;
    }

    public function page(Request $request, string $contest): Response
    {
        $c = $this->visible($request, $contest);

        return Inertia::render('contests/scoreboard', ['now' => now()->toIso8601String(), 'board' => $this->standings->forViewer($c, self::user($request))]);
    }

    public function json(Request $request, string $contest): JsonResponse
    {
        $c = $this->visible($request, $contest);

        return response()->json($this->standings->forViewer($c, self::user($request)))->header('Cache-Control', 'no-store, private');
    }

    public function csv(Request $request, string $contest, AuditLog $audit): StreamedResponse
    {
        $c = $this->contests->infoByPublicId($contest);
        abort_if($c === null || ! $this->contests->isJury(self::user($request), $c->id), 404);
        $board = $this->standings->board($c, 'jury');
        $emails = array_map(fn (array $p): string => $p['email'], $this->contests->participants($c->id));
        $uid = self::user($request)->getAuthIdentifier();
        $audit->record(new AuditEntry(is_int($uid) ? $uid : null, 'user', 'contest.results_exported', 'contest', $c->publicId, ['rows' => count($board['rows'])], $request->ip()));
        $labels = array_map(fn (array $p): string => $p['label'], $board['problems']);

        return response()->streamDownload(function () use ($c, $board, $emails, $labels): void {
            echo "\u{FEFF}";
            if ($c->isIoi()) {
                echo Csv::row(['rank', 'name', 'email', 'score', ...$labels]);
                foreach ($board['rows'] as $r) {
                    echo Csv::row([$r['rank'], $r['name'], $emails[$r['uid']] ?? '', $r['score'],
                        ...array_map(fn (string $l): ?int => isset($r['cells'][$l]) ? $r['cells'][$l]['score'] : null, $labels)]);
                }

                return;
            }
            $head = ['rank', 'name', 'email', 'solved', 'penalty'];
            foreach ($labels as $l) {
                array_push($head, "{$l} tries", "{$l} minute");
            }
            echo Csv::row($head);
            foreach ($board['rows'] as $r) {
                $cells = [];
                foreach ($labels as $l) {
                    $cell = $r['cells'][$l] ?? null;
                    $cells[] = $cell === null ? null : $cell['tries'] + ($cell['solved'] ? 1 : 0);
                    $cells[] = $cell !== null && $cell['solved'] && $cell['at'] !== null ? intdiv($cell['at'], 60) : null;
                }
                echo Csv::row([$r['rank'], $r['name'], $emails[$r['uid']] ?? '', $r['solved'], $r['penalty'], ...$cells]);
            }
        }, "results-{$c->publicId}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
