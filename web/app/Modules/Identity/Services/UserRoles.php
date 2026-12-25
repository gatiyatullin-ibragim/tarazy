<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Contracts\Roles;
use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

final class UserRoles implements Roles
{
    public function has(Authenticatable $user, Role $role): bool
    {
        return $user instanceof User && $user->hasRole($role);
    }
}
