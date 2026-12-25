<?php

declare(strict_types=1);

namespace App\Modules\Groups\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** What contests need from groups: which groups a teacher may use, and who is in them. */
interface GroupDirectory
{
    /** @return list<array{id: string, name: string, size: int}> groups the user owns (an admin: all groups) */
    public function usableBy(Authenticatable $user): array;

    /** @return list<int>|null member ids, or null if the group does not exist for this user */
    public function members(Authenticatable $user, string $groupPublicId): ?array;
}
