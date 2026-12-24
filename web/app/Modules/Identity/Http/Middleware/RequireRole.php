<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `role:teacher,admin`: passes if the user has any of the listed roles. */
final class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(401);
        }
        foreach ($roles as $role) {
            if ($user->hasRole(Role::from($role))) {
                return $next($request);
            }
        }
        abort(403);
    }
}
