<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Identity\Contracts\PresentsUsers;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function __construct(private readonly PresentsUsers $users) {}

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => ['user' => $user === null ? null : $this->users->forClient($user)],
            'locale' => app()->getLocale(),
            'locales' => Locales::supported(),
            't' => fn (): array => self::translations(app()->getLocale()),
            // `problems`: a list of reasons an action was refused (package import, check, publication), shown as a list.
            'flash' => ['status' => $request->session()->get('status'), 'problems' => $request->session()->get('problems')],
            // Public by design (Pusher protocol app key); the browser connects to Reverb on the same origin.
            'live' => ['key' => is_string($key = config('broadcasting.connections.reverb.key')) ? $key : ''],
        ];
    }

    /** @return array<string, string> UI strings for the locale, with fallback-locale strings for missing keys. */
    private static function translations(string $locale): array
    {
        $load = static function (string $l): array {
            $path = lang_path($l.'.json');
            if (! File::exists($path)) {
                return [];
            }
            /** @var array<string, string> $strings */
            $strings = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

            return $strings;
        };

        return [...$load(Locales::fallback()), ...$load($locale)];
    }
}
