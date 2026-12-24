<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Services\RoleAssignments;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('keeps students and teachers out of the admin area', function (Role $role) {
    $this->actingAs(userWith($role))->get('/admin/users')->assertForbidden();
})->with([Role::Student, Role::Teacher]);

it('sends guests to the sign-in page', function () {
    $this->get('/admin/users')->assertRedirect('/login');
});

it('lets an administrator list users', function () {
    $admin = userWith(Role::Admin);
    userWith(Role::Teacher);
    $this->actingAs($admin)->get('/admin/users')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/users')->has('users', 2));
});

it('grants a role and writes it to the audit log', function () {
    $admin = userWith(Role::Admin);
    $student = userWith();

    $this->actingAs($admin)->post("/admin/users/{$student->public_id}/roles", ['role' => 'teacher'])->assertRedirect();

    expect($student->fresh()->hasRole(Role::Teacher))->toBeTrue();
    $entry = DB::table('audit_log')->where('action', 'role.granted')->where('subject_id', $student->public_id)->sole();
    expect($entry->actor_id)->toBe($admin->id)
        ->and($entry->actor_kind)->toBe('user')
        ->and(json_decode($entry->diff, true))->toBe(['role' => 'teacher']);
});

it('rejects unknown roles', function () {
    $admin = userWith(Role::Admin);
    $student = userWith();
    $this->actingAs($admin)->post("/admin/users/{$student->public_id}/roles", ['role' => 'root'])->assertSessionHasErrors('role');
});

it('revokes a role and audits it', function () {
    $admin = userWith(Role::Admin);
    $teacher = userWith(Role::Teacher);
    $this->actingAs($admin)->delete("/admin/users/{$teacher->public_id}/roles/teacher")->assertRedirect();
    expect($teacher->fresh()->hasRole(Role::Teacher))->toBeFalse()
        ->and(DB::table('audit_log')->where('action', 'role.revoked')->count())->toBe(1);
});

it('never removes the last administrator', function () {
    $admin = userWith(Role::Admin);
    $this->actingAs($admin)->delete("/admin/users/{$admin->public_id}/roles/admin")->assertSessionHasErrors('role');
    expect($admin->fresh()->hasRole(Role::Admin))->toBeTrue();
});

it('does not audit a grant that changes nothing', function () {
    $teacher = userWith(Role::Teacher);
    $before = DB::table('audit_log')->count();
    expect(app(RoleAssignments::class)->grant($teacher, Role::Teacher, null))->toBeFalse()
        ->and(DB::table('audit_log')->count())->toBe($before);
});

it('bootstraps the first administrator from the console', function () {
    $user = userWith();
    $this->artisan('tarazy:role', ['email' => $user->email, 'role' => 'admin'])->assertSuccessful();
    expect($user->fresh()->hasRole(Role::Admin))->toBeTrue();
    expect(DB::table('audit_log')->where('action', 'role.granted')->value('actor_kind'))->toBe('console');
});

it('fails clearly for an unknown e-mail', function () {
    $this->artisan('tarazy:role', ['email' => 'nobody@example.test', 'role' => 'admin'])->assertFailed();
});

it('rejects an unknown role at the database level too', function () {
    $user = userWith();
    expect(fn () => DB::table('user_roles')->insert(['user_id' => $user->id, 'role' => 'root']))
        ->toThrow(QueryException::class);
});
