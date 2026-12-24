<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

it('renders the registration page', function () {
    $this->get('/register')->assertOk()->assertInertia(fn ($page) => $page->component('auth/register'));
});

it('registers a student, sends a verification e-mail and keeps them out of verified pages', function () {
    Notification::fake();

    $this->post('/register', [
        'name' => '  Демо Студент ',
        'email' => 'new.student@example.test',
        'password' => 'long-enough-pass',
        'password_confirmation' => 'long-enough-pass',
    ])->assertRedirect('/');

    $user = User::where('email', 'new.student@example.test')->firstOrFail();
    expect($user->name)->toBe('Демо Студент')
        ->and($user->roles())->toBe([Role::Student])
        ->and($user->public_id)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);

    $this->get('/settings/profile')->assertRedirect('/email/verify');
});

it('treats e-mail as case-insensitive and unique', function () {
    User::factory()->create(['email' => 'taken@example.test']);
    $this->post('/register', [
        'name' => 'X', 'email' => 'TAKEN@example.test',
        'password' => 'long-enough-pass', 'password_confirmation' => 'long-enough-pass',
    ])->assertSessionHasErrors('email');
    expect(User::count())->toBe(1);
});

it('requires at least ten characters of password', function () {
    $this->post('/register', [
        'name' => 'X', 'email' => 'a@example.test', 'password' => 'short', 'password_confirmation' => 'short',
    ])->assertSessionHasErrors('password');
});

it('never exposes the internal id or secrets to the client', function () {
    $user = userWith();
    $this->actingAs($user)->get('/')->assertInertia(fn ($page) => $page
        ->where('auth.user.id', $user->public_id)
        ->missing('auth.user.password')
        ->missing('auth.user.two_factor_secret'));
});
