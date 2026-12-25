<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\RoleAssignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

require_once __DIR__.'/Feature/Submissions/helpers.php';
require_once __DIR__.'/Feature/Problems/helpers.php';
require_once __DIR__.'/Feature/Contests/helpers.php';

/** A verified user with the given roles (student is always included, as for a self-registered account). */
function userWith(Role ...$roles): User
{
    $user = User::factory()->create();
    $assign = app(RoleAssignments::class);
    $assign->assignDefault($user);
    foreach ($roles as $role) {
        $assign->grant($user, $role, null);
    }

    return $user->refresh();
}
