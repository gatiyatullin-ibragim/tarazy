<?php

declare(strict_types=1);

it('asks for the password again before the security page', function () {
    $this->actingAs(userWith())->get('/settings/security')->assertRedirect('/user/confirm-password');
});

it('shows the security page after password confirmation', function () {
    $this->actingAs(userWith())->withSession(['auth.password_confirmed_at' => time()])
        ->get('/settings/security')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/security')->where('twoFactorEnabled', false));
});

it('updates profile, language and time zone', function () {
    $user = userWith();
    $this->actingAs($user)->put('/user/profile-information', [
        'name' => 'Новое Имя', 'email' => $user->email, 'locale' => 'en', 'timezone' => 'Asia/Aqtobe',
    ])->assertSessionHasNoErrors();
    $user->refresh();
    expect([$user->name, $user->locale, $user->timezone])->toBe(['Новое Имя', 'en', 'Asia/Aqtobe'])
        ->and($user->hasVerifiedEmail())->toBeTrue();
});

it('drops verification when the e-mail changes', function () {
    $user = userWith();
    $this->actingAs($user)->put('/user/profile-information', [
        'name' => $user->name, 'email' => 'changed@example.test', 'locale' => 'ru', 'timezone' => 'Asia/Almaty',
    ]);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('switches the interface language for guests through the session', function () {
    $this->post('/locale', ['locale' => 'en'])->assertRedirect();
    $this->get('/login')->assertInertia(fn ($page) => $page->where('locale', 'en')->where('t', fn ($t) => $t['auth.login.title'] === 'Sign in'));
});

it('falls back to English strings for Kazakh until they are translated', function () {
    $this->withSession(['locale' => 'kk'])->get('/login')
        ->assertInertia(fn ($page) => $page->where('locale', 'kk')->where('t', fn ($t) => $t['auth.login.title'] === 'Sign in'));
});
