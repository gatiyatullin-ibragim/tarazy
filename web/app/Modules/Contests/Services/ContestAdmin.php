<?php

declare(strict_types=1);

namespace App\Modules\Contests\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contests\Models\Announcement;
use App\Modules\Contests\Models\Clarification;
use App\Modules\Contests\Models\Contest;
use App\Modules\Contests\Models\ContestParticipant;
use App\Modules\Contests\Models\ContestProblem;
use App\Modules\Groups\Contracts\GroupDirectory;
use App\Modules\Identity\Contracts\Directory;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Contracts\Roles;
use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Support\Num;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the jury does with a contest. Rules that keep the scoreboard honest:
 * - rules, start, penalty and the problem set are fixed once the contest has started;
 * - the end may move (extension, or "end now"), never into the past;
 * - the freeze may be set while the contest runs; unfreezing is possible only after the end and is final;
 * - every change is audited and tells the scoreboard (ContestObserver) inside the same transaction.
 */
final class ContestAdmin
{
    public const MAX_PROBLEMS = 26;

    public const MAX_PARTICIPANTS = 5000;

    public function __construct(
        private readonly EloquentContests $contests,
        private readonly Roles $roles,
        private readonly Directory $directory,
        private readonly GroupDirectory $groups,
        private readonly ProblemCatalog $problems,
        private readonly ProblemAuthoring $authoring,
        private readonly AuditLog $audit,
    ) {}

    private static function id(Authenticatable $user): int
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : throw new \LogicException('user id must be an int');
    }

    /** @return Builder<Contest> contests the user judges: their own, or all for an administrator */
    public function judgedBy(Authenticatable $user): Builder
    {
        $q = Contest::query();

        return $this->roles->has($user, Role::Admin) ? $q : $q->where('owner_id', self::id($user));
    }

    public function find(Authenticatable $user, string $publicId): ?Contest
    {
        return $this->judgedBy($user)->with('problems')->where('public_id', $publicId)->first();
    }

    /**
     * @param  array{title: string, rules: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable,
     *     freeze_at: ?CarbonImmutable, penalty_minutes: int, penalize_ce: bool}  $data
     */
    public function create(Authenticatable $user, array $data, ?string $ip): Contest
    {
        if ($data['starts_at']->lessThan(now()->subMinutes(5))) {
            throw new ContestRefused('contests.refused.start_in_past');
        }
        self::checkSchedule($data['starts_at'], $data['ends_at'], $data['freeze_at']);

        return DB::transaction(function () use ($user, $data, $ip): Contest {
            $c = Contest::query()->create([...$data, 'title' => trim($data['title']), 'owner_id' => self::id($user)]);
            $this->record($user, 'contest.created', $c, self::describe($c), $ip);

            return $c;
        });
    }

    /**
     * @param  array{title: string, rules: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable,
     *     freeze_at: ?CarbonImmutable, penalty_minutes: int, penalize_ce: bool}  $data
     */
    public function update(Authenticatable $user, Contest $c, array $data, ?string $ip): void
    {
        DB::transaction(function () use ($user, $c, $data, $ip): void {
            $c = Contest::query()->whereKey($c->id)->lockForUpdate()->firstOrFail();
            $before = self::describe($c);
            if ($c->hasStarted()) {
                $locked = $data['rules'] !== $c->rules || ! $data['starts_at']->equalTo($c->starts_at)
                    || $data['penalty_minutes'] !== $c->penalty_minutes || $data['penalize_ce'] !== $c->penalize_ce;
                if ($locked) {
                    throw new ContestRefused('contests.refused.locked_after_start');
                }
                if (! $data['ends_at']->equalTo($c->ends_at) && $data['ends_at']->lessThan(now())) {
                    throw new ContestRefused('contests.refused.end_in_past');
                }
                $freezeChanged = ($data['freeze_at']?->getTimestamp()) !== ($c->freeze_at?->getTimestamp());
                if ($freezeChanged && $c->unfrozen_at !== null) {
                    throw new ContestRefused('contests.refused.already_unfrozen');
                }
            } elseif ($data['starts_at']->lessThan(now()->subMinutes(5))) {
                throw new ContestRefused('contests.refused.start_in_past');
            }
            self::checkSchedule($data['starts_at'], $data['ends_at'], $data['freeze_at']);
            $c->update([...$data, 'title' => trim($data['title'])]);
            $this->record($user, 'contest.updated', $c, ['before' => $before, 'after' => self::describe($c)], $ip);
            $this->contests->notify($c->id);
        });
    }

    public function freezeNow(Authenticatable $user, Contest $c, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $ip): void {
            if (! $c->hasStarted() || $c->hasEnded()) {
                throw new ContestRefused('contests.refused.not_running');
            }
            if ($c->freeze_at !== null && $c->freeze_at->lessThanOrEqualTo(now())) {
                throw new ContestRefused('contests.refused.already_frozen');
            }
            $c->update(['freeze_at' => CarbonImmutable::now()]);
            $this->record($user, 'contest.frozen', $c, ['freeze_at' => $c->freeze_at?->toIso8601String()], $ip);
        });
    }

    public function unfreeze(Authenticatable $user, Contest $c, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $ip): void {
            if ($c->freeze_at === null || $c->unfrozen_at !== null) {
                throw new ContestRefused('contests.refused.not_frozen');
            }
            $latest = $c->ends_at->addMinutes(Num::int(ContestParticipant::query()->where('contest_id', $c->id)->max('extra_minutes')));
            if (now()->lessThan($latest)) {
                throw new ContestRefused('contests.refused.unfreeze_before_end');
            }
            $c->update(['unfrozen_at' => CarbonImmutable::now()]);
            $this->record($user, 'contest.unfrozen', $c, [], $ip);
        });
    }

    public function endNow(Authenticatable $user, Contest $c, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $ip): void {
            if (! $c->hasStarted() || $c->hasEnded()) {
                throw new ContestRefused('contests.refused.not_running');
            }
            $now = CarbonImmutable::now();
            // A freeze planned for later never happens; one already in force stays.
            $freeze = $c->freeze_at !== null && $c->freeze_at->lessThanOrEqualTo($now) ? $c->freeze_at : null;
            $c->update(['ends_at' => $now, 'freeze_at' => $freeze]);
            $this->record($user, 'contest.ended_early', $c, ['ends_at' => $now->toIso8601String()], $ip);
        });
    }

    public function addProblem(Authenticatable $user, Contest $c, string $slug, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $slug, $ip): void {
            $this->beforeStart($c);
            $problemId = $this->problems->publishedId($slug, listedOnly: false);
            // A problem kept out of the catalogue is usable only by those who manage it.
            if ($problemId === null || ($this->problems->publishedId($slug) === null && ! $this->authoring->canManage($user, $problemId))) {
                throw new ContestRefused('contests.refused.problem_unknown');
            }
            if (ContestProblem::query()->where('contest_id', $c->id)->where('problem_id', $problemId)->exists()) {
                throw new ContestRefused('contests.refused.problem_twice');
            }
            $labels = ContestProblem::query()->where('contest_id', $c->id)->pluck('label')->map(fn (mixed $l): string => is_string($l) ? $l : '')->all();
            if (count($labels) >= self::MAX_PROBLEMS) {
                throw new ContestRefused('contests.refused.too_many_problems');
            }
            // A free letter: at most 26 problems, checked above.
            $label = array_values(array_diff(range('A', 'Z'), $labels))[0] ?? 'Z';
            $version = $this->problems->judgingSpec($problemId)->versionId;
            ContestProblem::query()->create(['contest_id' => $c->id, 'label' => $label, 'problem_id' => $problemId, 'problem_version_id' => $version]);
            $this->record($user, 'contest.problem_added', $c, ['label' => $label, 'slug' => $slug, 'version_id' => $version], $ip);
        });
    }

    public function removeProblem(Authenticatable $user, Contest $c, string $label, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $label, $ip): void {
            $this->beforeStart($c);
            $n = ContestProblem::query()->where('contest_id', $c->id)->where('label', $label)->delete();
            if ($n > 0) {
                $this->record($user, 'contest.problem_removed', $c, ['label' => $label], $ip);
            }
        });
    }

    /** @return int how many people were added */
    public function addGroup(Authenticatable $user, Contest $c, string $groupPublicId, ?string $ip): int
    {
        $members = $this->groups->members($user, $groupPublicId) ?? throw new ContestRefused('contests.refused.group_unknown');

        return $this->addParticipants($user, $c, $members, ['group' => $groupPublicId], $ip);
    }

    /**
     * @param  list<string>  $emails
     * @return array{added: int, unknown: list<string>}
     */
    public function addEmails(Authenticatable $user, Contest $c, array $emails, ?string $ip): array
    {
        $emails = array_values(array_unique(array_filter(array_map(fn (string $e): string => mb_strtolower(trim($e)), $emails), fn (string $e): bool => $e !== '')));
        $found = $this->directory->idsByEmail($emails);
        $added = $this->addParticipants($user, $c, array_values($found), ['emails' => count($found)], $ip);

        return ['added' => $added, 'unknown' => array_values(array_diff($emails, array_keys($found)))];
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $how
     */
    private function addParticipants(Authenticatable $user, Contest $c, array $userIds, array $how, ?string $ip): int
    {
        return $this->locked($c, function (Contest $c) use ($user, $userIds, $how, $ip): int {
            if ($c->hasEnded()) {
                throw new ContestRefused('contests.refused.ended');
            }
            $have = ContestParticipant::query()->where('contest_id', $c->id)->whereIn('user_id', $userIds)->pluck('user_id')->map(Num::int(...))->all();
            $new = array_values(array_diff(array_unique($userIds), $have));
            if (ContestParticipant::query()->where('contest_id', $c->id)->count() + count($new) > self::MAX_PARTICIPANTS) {
                throw new ContestRefused('contests.refused.too_many_participants');
            }
            foreach (array_chunk($new, 500) as $chunk) {
                ContestParticipant::query()->insert(array_map(fn (int $id): array => ['contest_id' => $c->id, 'user_id' => $id], $chunk));
            }
            if ($new !== []) {
                $this->record($user, 'contest.participants_added', $c, [...$how, 'user_ids' => $new], $ip);
            }

            return count($new);
        });
    }

    public function removeParticipant(Authenticatable $user, Contest $c, int $userId, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $userId, $ip): void {
            // After the start a participant may have results; removing them would rewrite the standings.
            $this->beforeStart($c);
            if (ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->delete() > 0) {
                $this->record($user, 'contest.participant_removed', $c, ['user_id' => $userId], $ip);
            }
        });
    }

    public function setExtraMinutes(Authenticatable $user, Contest $c, int $userId, int $minutes, ?string $ip): void
    {
        $this->locked($c, function (Contest $c) use ($user, $userId, $minutes, $ip): void {
            if ($c->unfrozen_at !== null) {
                throw new ContestRefused('contests.refused.already_unfrozen');
            }
            $p = ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->first()
                ?? throw new ContestRefused('contests.refused.participant_unknown');
            $before = $p->extra_minutes;
            ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->update(['extra_minutes' => $minutes]);
            $this->record($user, 'contest.extra_time_set', $c, ['user_id' => $userId, 'from' => $before, 'to' => $minutes], $ip);
        });
    }

    public function announce(Authenticatable $user, Contest $c, string $body, ?string $ip): void
    {
        DB::transaction(function () use ($user, $c, $body, $ip): void {
            $a = Announcement::query()->create(['contest_id' => $c->id, 'author_id' => self::id($user), 'body' => trim($body)]);
            $this->record($user, 'contest.announced', $c, ['announcement_id' => $a->id], $ip);
        });
    }

    public function answer(Authenticatable $user, Contest $c, string $clarificationId, string $answer, bool $public, ?string $ip): void
    {
        DB::transaction(function () use ($user, $c, $clarificationId, $answer, $public, $ip): void {
            $q = Clarification::query()->where('contest_id', $c->id)->where('public_id', $clarificationId)->lockForUpdate()->first()
                ?? throw new ContestRefused('contests.refused.question_unknown');
            $q->update(['answer' => trim($answer), 'answered_by' => self::id($user), 'answered_at' => now(), 'public' => $public]);
            $this->record($user, 'contest.question_answered', $c, ['clarification' => $q->public_id, 'public' => $public], $ip);
        });
    }

    /** A participant's question; possible from the start until the participant's end. */
    public function ask(int $userId, Contest $c, ?string $label, string $question): Clarification
    {
        $p = ContestParticipant::query()->where('contest_id', $c->id)->where('user_id', $userId)->first()
            ?? throw new ContestRefused('contests.refused.not_participant');
        if (! $c->hasStarted() || now()->greaterThanOrEqualTo($c->ends_at->addMinutes($p->extra_minutes))) {
            throw new ContestRefused('contests.refused.not_running');
        }
        $problemId = $label === null ? null : ContestProblem::query()->where('contest_id', $c->id)->where('label', $label)->value('id');
        if ($label !== null && $problemId === null) {
            throw new ContestRefused('contests.refused.problem_unknown');
        }
        if (Clarification::query()->where('contest_id', $c->id)->where('user_id', $userId)->where('created_at', '>', now()->subHour())->count() >= 20) {
            throw new ContestRefused('contests.refused.too_many_questions');
        }

        return Clarification::query()->create(['contest_id' => $c->id, 'user_id' => $userId, 'contest_problem_id' => $problemId, 'question' => trim($question)]);
    }

    private static function checkSchedule(CarbonImmutable $start, CarbonImmutable $end, ?CarbonImmutable $freeze): void
    {
        if (! $start->lessThan($end) || $start->diffInDays($end) > 30) {
            throw new ContestRefused('contests.refused.schedule');
        }
        if ($freeze !== null && ($freeze->lessThan($start) || $freeze->greaterThan($end))) {
            throw new ContestRefused('contests.refused.freeze_outside');
        }
    }

    private function beforeStart(Contest $c): void
    {
        if ($c->hasStarted()) {
            throw new ContestRefused('contests.refused.locked_after_start');
        }
    }

    /**
     * Runs a change under the contest row lock and tells the scoreboard.
     *
     * @template T
     *
     * @param  callable(Contest): T  $change
     * @return T
     */
    private function locked(Contest $c, callable $change): mixed
    {
        return DB::transaction(function () use ($c, $change): mixed {
            $locked = Contest::query()->whereKey($c->id)->lockForUpdate()->firstOrFail();
            $result = $change($locked);
            $this->contests->notify($c->id);

            return $result;
        });
    }

    /** @return array<string, mixed> */
    private static function describe(Contest $c): array
    {
        return [
            'title' => $c->title,
            'rules' => $c->rules,
            'starts_at' => $c->starts_at->toIso8601String(),
            'ends_at' => $c->ends_at->toIso8601String(),
            'freeze_at' => $c->freeze_at?->toIso8601String(),
            'penalty_minutes' => $c->penalty_minutes,
            'penalize_ce' => $c->penalize_ce,
        ];
    }

    /** @param array<string, mixed> $diff */
    private function record(Authenticatable $user, string $action, Contest $c, array $diff, ?string $ip): void
    {
        $this->audit->record(new AuditEntry(self::id($user), 'user', $action, 'contest', $c->public_id, $diff, $ip));
    }
}
