<?php

declare(strict_types=1);

namespace App\Modules\Contests\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contests\Contracts\ContestClosed;
use App\Modules\Contests\Contracts\ContestDirectory;
use App\Modules\Contests\Contracts\ContestEntry;
use App\Modules\Contests\Contracts\ContestInfo;
use App\Modules\Contests\Contracts\ContestObserver;
use App\Modules\Contests\Contracts\ContestProblemInfo;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Models\ContestParticipant;
use App\Modules\Contests\Models\ContestProblem;
use App\Modules\Identity\Contracts\Directory;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Contracts\Roles;
use App\Modules\Problems\Contracts\ProblemCatalog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

final class EloquentContests implements ContestDirectory
{
    public function __construct(
        private readonly Roles $roles,
        private readonly Directory $directory,
        private readonly ProblemCatalog $problems,
        private readonly AuditLog $audit,
        private readonly Container $container,
    ) {}

    public static function toInfo(Contest $c): ContestInfo
    {
        return new ContestInfo(
            id: $c->id,
            publicId: $c->public_id,
            title: $c->title,
            rules: $c->rules,
            startsAt: $c->starts_at,
            endsAt: $c->ends_at,
            freezeAt: $c->freeze_at,
            unfrozenAt: $c->unfrozen_at,
            penaltyMinutes: $c->penalty_minutes,
            penalizeCe: $c->penalize_ce,
            problems: array_values($c->problems->map(fn (ContestProblem $p) => new ContestProblemInfo($p->id, $p->label, $p->problem_id, $p->problem_version_id))->all()),
        );
    }

    /** Tells the scoreboard (and anyone else registered) that a contest changed; call inside the transaction. */
    public function notify(int $contestId): void
    {
        foreach ($this->container->tagged(ContestObserver::CONTEST_OBSERVERS) as $observer) {
            if ($observer instanceof ContestObserver) {
                $observer->contestChanged($contestId);
            }
        }
    }

    public function info(int $contestId): ?ContestInfo
    {
        $c = Contest::query()->with('problems')->find($contestId);

        return $c === null ? null : self::toInfo($c);
    }

    public function infoByPublicId(string $publicId): ?ContestInfo
    {
        $c = Contest::query()->with('problems')->where('public_id', $publicId)->first();

        return $c === null ? null : self::toInfo($c);
    }

    public function isJury(Authenticatable $user, int $contestId): bool
    {
        if ($this->roles->has($user, Role::Admin)) {
            return Contest::query()->whereKey($contestId)->exists();
        }

        return $this->roles->has($user, Role::Teacher)
            && Contest::query()->whereKey($contestId)->where('owner_id', $user->getAuthIdentifier())->exists();
    }

    public function isParticipant(int $userId, int $contestId): bool
    {
        return ContestParticipant::query()->where('contest_id', $contestId)->where('user_id', $userId)->exists();
    }

    public function canView(Authenticatable $user, int $contestId): bool
    {
        $id = $user->getAuthIdentifier();

        return (is_int($id) && $this->isParticipant($id, $contestId)) || $this->isJury($user, $contestId);
    }

    public function entry(Authenticatable $user, string $contestPublicId, string $label): ContestEntry
    {
        $userId = $user->getAuthIdentifier();
        $c = Contest::query()->where('public_id', $contestPublicId)->first();
        $p = $c === null ? null : ContestProblem::query()->where('contest_id', $c->id)->where('label', $label)->first();
        $participant = $c === null || ! is_int($userId) ? null
            : ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->first();
        // Not a participant looks exactly like a contest that does not exist.
        if ($c === null || $p === null || $participant === null) {
            throw new ContestClosed('not_found');
        }
        $now = now();
        if ($now->lessThan($c->starts_at)) {
            throw new ContestClosed('not_started');
        }
        if ($now->greaterThanOrEqualTo($c->ends_at->addMinutes($participant->extra_minutes))) {
            throw new ContestClosed('ended');
        }

        return new ContestEntry($c->id, $p->problem_id, $p->problem_version_id, $c->rules === 'ioi' ? 'points' : 'verdict');
    }

    public function problemDetails(ContestInfo $contest): array
    {
        $titles = $this->problems->versionSummaries(array_map(fn (ContestProblemInfo $p): int => $p->versionId, $contest->problems));
        $out = [];
        foreach ($contest->problems as $p) {
            $out[$p->label] = [
                'title' => $titles[$p->versionId]['title'] ?? $p->label,
                'version' => $titles[$p->versionId]['version'] ?? 0,
                'newer_version' => $this->problems->judgingSpec($p->problemId)->versionId !== $p->versionId,
            ];
        }

        return $out;
    }

    public function participants(int $contestId): array
    {
        $rows = ContestParticipant::query()->where('contest_id', $contestId)->get(['user_id', 'extra_minutes']);
        $people = $this->directory->people(array_values($rows->map(fn (ContestParticipant $p): int => $p->user_id)->all()));
        $out = [];
        foreach ($rows as $r) {
            $person = $people[$r->user_id] ?? ['name' => '?', 'email' => ''];
            $out[$r->user_id] = ['name' => $person['name'], 'email' => $person['email'], 'extra_minutes' => $r->extra_minutes];
        }

        return $out;
    }

    public function repin(Authenticatable $actor, int $contestId, int $contestProblemId, ?string $ip): bool
    {
        return DB::transaction(function () use ($actor, $contestId, $contestProblemId, $ip): bool {
            $p = ContestProblem::query()->where('contest_id', $contestId)->whereKey($contestProblemId)->lockForUpdate()->firstOrFail();
            $latest = $this->problems->judgingSpec($p->problem_id)->versionId;
            if ($latest === $p->problem_version_id) {
                return false;
            }
            $from = $p->problem_version_id;
            $p->update(['problem_version_id' => $latest]);
            $actorId = $actor->getAuthIdentifier();
            $contest = Contest::query()->findOrFail($contestId);
            $this->audit->record(new AuditEntry(is_int($actorId) ? $actorId : null, 'user', 'contest.problem_repinned', 'contest',
                $contest->public_id, ['label' => $p->label, 'from_version_id' => $from, 'to_version_id' => $latest], $ip));
            $this->notify($contestId);

            return true;
        });
    }
}
