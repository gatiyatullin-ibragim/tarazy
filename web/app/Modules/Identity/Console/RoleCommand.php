<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\RoleAssignments;
use DomainException;
use Illuminate\Console\Command;

/** Bootstrap the first administrator, or manage roles without the web UI. Audited as actor "console". */
final class RoleCommand extends Command
{
    protected $signature = 'tarazy:role {email} {role : student|teacher|admin} {--revoke}';

    protected $description = 'Grant or revoke a role for a user';

    public function handle(RoleAssignments $roles): int
    {
        $user = User::where('email', (string) $this->argument('email'))->first();
        $role = Role::tryFrom((string) $this->argument('role'));
        if ($user === null || $role === null) {
            $this->error($user === null ? 'No user with this e-mail.' : 'Unknown role.');

            return self::FAILURE;
        }
        try {
            $changed = $this->option('revoke') ? $roles->revoke($user, $role, null) : $roles->grant($user, $role, null);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($changed ? 'Done.' : 'Nothing to change.');

        return self::SUCCESS;
    }
}
