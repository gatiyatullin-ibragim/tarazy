<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class UserController
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $page = User::query()
            ->when($q !== '', function ($query) use ($q): void {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like));
            })
            ->orderBy('id')
            ->cursorPaginate(50)
            ->withQueryString();

        /** @var array<int, list<string>> $roles */
        $roles = DB::table('user_roles')->whereIn('user_id', $page->getCollection()->pluck('id'))
            ->orderBy('role')->get()->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('role')->all())->all();

        return Inertia::render('admin/users', [
            'q' => $q,
            'users' => $page->getCollection()->map(fn (User $u): array => [
                'id' => $u->public_id,
                'name' => $u->name,
                'email' => $u->email,
                'verified' => $u->email_verified_at !== null,
                'roles' => $roles[$u->id] ?? [],
            ])->values(),
            'next' => $page->nextPageUrl(),
            'prev' => $page->previousPageUrl(),
            'allRoles' => array_map(static fn (Role $r): string => $r->value, Role::cases()),
        ]);
    }
}
