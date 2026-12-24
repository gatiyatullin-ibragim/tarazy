<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

beforeEach(fn () => RateLimiter::clear('login'));

it('signs in with the right password', function () {
    $user = User::factory()->create();
    $this->post('/login', ['email' => $user->email, 'password' => 'password-for-tests'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong password with a generic message', function () {
    $user = User::factory()->create();
    $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);
    $this->assertGuest();
});

it('throttles repeated failures for one account', function () {
    $user = User::factory()->create();
    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
    }
    $this->post('/login', ['email' => $user->email, 'password' => 'password-for-tests'])->assertStatus(429);
    $this->assertGuest();
});

it('asks for a TOTP code when two-factor protection is on', function () {
    $google2fa = new Google2FA;
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-one-1', 'recovery-code-two-2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post('/login', ['email' => $user->email, 'password' => 'password-for-tests'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => '000000'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => $google2fa->getCurrentOtp($secret)])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('accepts a recovery code once', function () {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-one-1', 'recovery-code-two-2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post('/login', ['email' => $user->email, 'password' => 'password-for-tests']);
    $this->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-one-1'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);

    expect($user->fresh()->recoveryCodes())->not->toContain('recovery-code-one-1');
});
