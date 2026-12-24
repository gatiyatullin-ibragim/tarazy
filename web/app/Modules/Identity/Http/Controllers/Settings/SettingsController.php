<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Settings;

use App\Modules\Identity\Models\User;
use App\Support\Locales;
use DateTimeZone;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SettingsController
{
    public function profile(): Response
    {
        return Inertia::render('settings/profile', [
            'locales' => Locales::supported(),
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
    }

    /** Behind `password.confirm`: enabling or reading 2FA secrets requires a fresh password confirmation. */
    public function security(Request $request): Response
    {
        $user = $request->user();
        assert($user instanceof User);

        return Inertia::render('settings/security', [
            'twoFactorEnabled' => $user->hasTwoFactorEnabled(),
            'twoFactorPending' => $user->two_factor_secret !== null && ! $user->hasTwoFactorEnabled(),
        ]);
    }
}
