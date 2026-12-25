<?php

declare(strict_types=1);

namespace App\Modules\Groups\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Groups\Contracts\GroupDirectory;
use App\Modules\Groups\Models\Group;
use App\Modules\Groups\Models\GroupMember;
use App\Modules\Identity\Contracts\Directory;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Contracts\Roles;
use App\Support\Num;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Groups of students owned by a teacher. Every change is audited (brief §9). */
final class Groups implements GroupDirectory
{
    public const MAX_MEMBERS = 2000;

    public function __construct(
        private readonly Roles $roles,
        private readonly Directory $directory,
        private readonly AuditLog $audit,
    ) {}

    private static function id(Authenticatable $user): int
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : throw new \LogicException('user id must be an int');
    }

    /** @return Builder<Group> */
    public function visibleTo(Authenticatable $user): Builder
    {
        $q = Group::query();

        return $this->roles->has($user, Role::Admin) ? $q : $q->where('owner_id', self::id($user));
    }

    public function find(Authenticatable $user, string $publicId): ?Group
    {
        return $this->visibleTo($user)->where('public_id', $publicId)->first();
    }

    public function usableBy(Authenticatable $user): array
    {
        $out = [];
        foreach ($this->visibleTo($user)->orderBy('name')->get() as $g) {
            $out[] = ['id' => $g->public_id, 'name' => $g->name, 'size' => GroupMember::query()->where('group_id', $g->id)->count()];
        }

        return $out;
    }

    public function members(Authenticatable $user, string $groupPublicId): ?array
    {
        return $this->find($user, $groupPublicId)?->memberIds();
    }

    public function create(Authenticatable $user, string $name, ?string $ip): Group
    {
        return DB::transaction(function () use ($user, $name, $ip): Group {
            $g = Group::query()->create(['name' => trim($name), 'owner_id' => self::id($user)]);
            $this->record($user, 'group.created', $g, ['name' => $g->name], $ip);

            return $g;
        });
    }

    public function rename(Authenticatable $user, Group $g, string $name, ?string $ip): void
    {
        DB::transaction(function () use ($user, $g, $name, $ip): void {
            $old = $g->name;
            $g->update(['name' => trim($name)]);
            $this->record($user, 'group.renamed', $g, ['from' => $old, 'to' => $g->name], $ip);
        });
    }

    /**
     * Adds verified accounts by e-mail; returns the addresses that matched no verified account.
     *
     * @param  list<string>  $emails
     * @return array{added: int, unknown: list<string>, full: bool}
     */
    public function addMembers(Authenticatable $user, Group $g, array $emails, ?string $ip): array
    {
        $emails = array_values(array_unique(array_filter(array_map(fn (string $e): string => mb_strtolower(trim($e)), $emails), fn (string $e): bool => $e !== '')));
        $found = $this->directory->idsByEmail($emails);
        $unknown = array_values(array_diff($emails, array_keys($found)));

        return DB::transaction(function () use ($user, $g, $found, $unknown, $ip): array {
            Group::query()->whereKey($g->id)->lockForUpdate()->first();
            $have = GroupMember::query()->where('group_id', $g->id)->count();
            $ids = array_values($found);
            $new = array_values(array_diff($ids, GroupMember::query()->where('group_id', $g->id)->whereIn('user_id', $ids)->pluck('user_id')->map(Num::int(...))->all()));
            if ($have + count($new) > self::MAX_MEMBERS) {
                return ['added' => 0, 'unknown' => $unknown, 'full' => true];
            }
            foreach ($new as $id) {
                GroupMember::query()->insert(['group_id' => $g->id, 'user_id' => $id]);
            }
            if ($new !== []) {
                $this->record($user, 'group.members_added', $g, ['user_ids' => $new], $ip);
            }

            return ['added' => count($new), 'unknown' => $unknown, 'full' => false];
        });
    }

    public function removeMember(Authenticatable $user, Group $g, int $memberId, ?string $ip): bool
    {
        return DB::transaction(function () use ($user, $g, $memberId, $ip): bool {
            $n = GroupMember::query()->where('group_id', $g->id)->where('user_id', $memberId)->delete();
            if ($n > 0) {
                $this->record($user, 'group.member_removed', $g, ['user_id' => $memberId], $ip);
            }

            return $n > 0;
        });
    }

    public function delete(Authenticatable $user, Group $g, ?string $ip): void
    {
        DB::transaction(function () use ($user, $g, $ip): void {
            $this->record($user, 'group.deleted', $g, ['name' => $g->name], $ip);
            $g->delete();
        });
    }

    /** @param array<string, mixed> $diff */
    private function record(Authenticatable $user, string $action, Group $g, array $diff, ?string $ip): void
    {
        $this->audit->record(new AuditEntry(self::id($user), 'user', $action, 'group', $g->public_id, $diff, $ip));
    }
}
