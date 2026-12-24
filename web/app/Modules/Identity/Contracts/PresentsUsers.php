<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** The only way code outside Identity turns the signed-in user into data for the client. */
interface PresentsUsers
{
    /**
     * @return array{id: string, name: string, email: string, roles: list<string>, emailVerified: bool, twoFactorEnabled: bool, locale: string, timezone: string}
     */
    public function forClient(Authenticatable $user): array;
}
