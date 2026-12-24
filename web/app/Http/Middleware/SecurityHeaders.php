<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Content-Security-Policy without 'unsafe-inline' (brief §9): scripts and styles need the per-request nonce,
 * generated here, handed to Vite for its tags and read by the Blade root view for the inline theme script. In development the Vite dev server origin is allowed as well.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(40);
        $request->attributes->set('csp_nonce', $nonce);
        Vite::useCspNonce($nonce);
        $response = $next($request);

        $dev = '';
        $devConnect = '';
        if (Vite::isRunningHot()) {
            $hot = rtrim((string) file_get_contents(public_path('hot')));
            $dev = ' '.$hot;
            $devConnect = ' '.$hot.' '.preg_replace('#^http#', 'ws', $hot);
        }
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'{$dev}",
            "style-src 'self' 'nonce-{$nonce}'{$dev}",
            "img-src 'self' data:",
            "font-src 'self'{$dev}",
            "connect-src 'self'{$devConnect}",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        return $response;
    }
}
