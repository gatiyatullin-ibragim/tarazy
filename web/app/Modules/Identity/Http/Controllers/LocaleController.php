<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class LocaleController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(Locales::supported())]]);
        $request->session()->put('locale', $data['locale']);
        $user = $request->user();
        if ($user instanceof User) {
            $user->forceFill(['locale' => $data['locale']])->save();
        }

        return back();
    }
}
