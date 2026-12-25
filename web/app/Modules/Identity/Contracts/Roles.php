<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** Role checks for other modules (they never read user_roles themselves). */
interface Roles
{
    public function has(Authenticatable $user, Role $role): bool;
}
