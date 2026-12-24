<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Presenters;

use App\Modules\Identity\Contracts\PresentsUsers;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

final class UserPresenter implements PresentsUsers
{
    public function forClient(Authenticatable $user): array
    {
        if (! $user instanceof User) {
            throw new InvalidArgumentException('Unsupported user type '.$user::class);
        }

        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => array_map(static fn (Role $r): string => $r->value, $user->roles()),
            'emailVerified' => $user->hasVerifiedEmail(),
            'twoFactorEnabled' => $user->hasTwoFactorEnabled(),
            'locale' => $user->locale,
            'timezone' => $user->timezone,
        ];
    }
}
