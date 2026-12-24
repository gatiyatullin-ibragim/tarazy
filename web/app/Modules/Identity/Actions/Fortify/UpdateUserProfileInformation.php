<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions\Fortify;

use App\Modules\Identity\Models\User;
use App\Support\Locales;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

final class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /** @param array<string, string> $input */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254', Rule::unique('users', 'email')->ignore($user->id)],
            'locale' => ['required', Rule::in(Locales::supported())],
            'timezone' => ['required', 'timezone:all'],
        ])->validateWithBag('updateProfileInformation');

        $emailChanged = mb_strtolower($input['email']) !== mb_strtolower($user->email);
        $user->forceFill([
            'name' => trim($input['name']),
            'email' => $input['email'],
            'locale' => $input['locale'],
            'timezone' => $input['timezone'],
            'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
        ])->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }
    }
}
