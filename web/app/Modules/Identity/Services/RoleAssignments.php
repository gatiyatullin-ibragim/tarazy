<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Grants and revokes roles. Every change by a person or console is audited in the same transaction. */
final class RoleAssignments
{
    public function __construct(private readonly AuditLog $audit) {}

    /** Default role of a self-registered account. Not an administrator action, so not audited. */
    public function assignDefault(User $user): void
    {
        DB::table('user_roles')->insertOrIgnore(['user_id' => $user->id, 'role' => Role::Student->value]);
        $user->forgetRoles();
    }

    /** @return bool false if the user already had the role */
    public function grant(User $target, Role $role, ?User $actor, ?string $ip = null): bool
    {
        return DB::transaction(function () use ($target, $role, $actor, $ip): bool {
            $inserted = DB::table('user_roles')->insertOrIgnore([
                'user_id' => $target->id,
                'role' => $role->value,
                'granted_by' => $actor?->id,
            ]) === 1;
            if ($inserted) {
                $this->audit->record(new AuditEntry(
                    actorId: $actor?->id,
                    actorKind: $actor === null ? 'console' : 'user',
                    action: 'role.granted',
                    subjectType: 'user',
                    subjectId: $target->public_id,
                    diff: ['role' => $role->value],
                    ip: $ip,
                ));
            }
            $target->forgetRoles();

            return $inserted;
        });
    }

    /**
     * @return bool false if the user did not have the role
     *
     * @throws DomainException when the last administrator would lose the role
     */
    public function revoke(User $target, Role $role, ?User $actor, ?string $ip = null): bool
    {
        return DB::transaction(function () use ($target, $role, $actor, $ip): bool {
            if ($role === Role::Admin) {
                // Lock admin rows so two concurrent revocations cannot remove the last administrator.
                $admins = DB::table('user_roles')->where('role', Role::Admin->value)->lockForUpdate()->pluck('user_id');
                if ($admins->count() === 1 && $admins->contains($target->id)) {
                    throw new DomainException(__('roles.last_admin'));
                }
            }
            $deleted = DB::table('user_roles')->where(['user_id' => $target->id, 'role' => $role->value])->delete() === 1;
            if ($deleted) {
                $this->audit->record(new AuditEntry(
                    actorId: $actor?->id,
                    actorKind: $actor === null ? 'console' : 'user',
                    action: 'role.revoked',
                    subjectType: 'user',
                    subjectId: $target->public_id,
                    diff: ['role' => $role->value],
                    ip: $ip,
                ));
            }
            $target->forgetRoles();

            return $deleted;
        });
    }
}
