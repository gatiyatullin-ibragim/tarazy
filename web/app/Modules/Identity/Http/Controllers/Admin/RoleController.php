<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\RoleAssignments;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RoleController
{
    public function __construct(private readonly RoleAssignments $roles) {}

    public function store(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::enum(Role::class)]]);
        $this->roles->grant($user, Role::from($data['role']), $this->actor($request), $request->ip());

        return back()->with('status', __('roles.granted'));
    }

    public function destroy(Request $request, User $user, Role $role): RedirectResponse
    {
        try {
            $this->roles->revoke($user, $role, $this->actor($request), $request->ip());
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['role' => $e->getMessage()]);
        }

        return back()->with('status', __('roles.revoked'));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
