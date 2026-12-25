<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\RoleAssignments;
use App\Modules\Problems\Services\DemoProblems;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Local demo accounts and demo problems only. They are fictional and say so in their names; the password comes from DEMO_PASSWORD,
 * which `make up` generates into .env. Refuses to run in production.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(RoleAssignments $roles, DemoProblems $problems): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo accounts are never created in production.');
        }
        $password = config()->string('app.demo_password');
        if (strlen($password) < 10) {
            throw new RuntimeException('Set DEMO_PASSWORD (at least 10 characters) in .env first.');
        }
        $accounts = [
            ['demo-student@example.test', 'Демо-студент 01', [Role::Student]],
            // Two more participants for the demo contest (the e2e contest test signs all three in).
            ['demo-student02@example.test', 'Демо-студент 02', [Role::Student]],
            ['demo-student03@example.test', 'Демо-студент 03', [Role::Student]],
            ['demo-teacher@example.test', 'Демо-преподаватель', [Role::Student, Role::Teacher]],
            ['demo-admin@example.test', 'Демо-администратор', [Role::Student, Role::Admin]],
        ];
        foreach ($accounts as [$email, $name, $grant]) {
            $user = User::firstOrCreate(['email' => $email], [
                'name' => $name, 'password' => $password, 'email_verified_at' => now(),
            ]);
            foreach ($grant as $role) {
                $roles->grant($user, $role, null);
            }
        }
        // Original demo problems; their tests go to object storage (needs `make garage-init`, part of `make up`).
        $problems->install();
    }
}
