<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Locale: the account's choice, then the session's, then the browser's, then the default (ru). */
final class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = Locales::supported();
        $candidates = [
            $request->user()?->getAttribute('locale'),
            $request->hasSession() ? $request->session()->get('locale') : null,
            $request->getPreferredLanguage($supported),
        ];
        foreach ($candidates as $locale) {
            if (is_string($locale) && in_array($locale, $supported, true)) {
                app()->setLocale($locale);
                break;
            }
        }

        return $next($request);
    }
}
