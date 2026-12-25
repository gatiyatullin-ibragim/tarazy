<?php

declare(strict_types=1);

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Actions\Fortify\CreateNewUser;
use App\Modules\Identity\Actions\Fortify\ResetUserPassword;
use App\Modules\Identity\Actions\Fortify\UpdateUserPassword;
use App\Modules\Identity\Actions\Fortify\UpdateUserProfileInformation;
use App\Modules\Identity\Console\RoleCommand;
use App\Modules\Identity\Contracts\Directory;
use App\Modules\Identity\Contracts\PresentsUsers;
use App\Modules\Identity\Contracts\Roles;
use App\Modules\Identity\Http\Middleware\RequireRole;
use App\Modules\Identity\Http\Presenters\UserPresenter;
use App\Modules\Identity\Services\UserDirectory;
use App\Modules\Identity\Services\UserRoles;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PresentsUsers::class, UserPresenter::class);
        $this->app->singleton(Roles::class, UserRoles::class);
        $this->app->singleton(Directory::class, UserDirectory::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('role', RequireRole::class);
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([RoleCommand::class]);
        }

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        Fortify::loginView(fn (Request $r) => Inertia::render('auth/login', ['status' => $r->session()->get('status')]));
        Fortify::registerView(fn () => Inertia::render('auth/register'));
        Fortify::requestPasswordResetLinkView(fn (Request $r) => Inertia::render('auth/forgot-password', ['status' => $r->session()->get('status')]));
        Fortify::resetPasswordView(fn (Request $r) => Inertia::render('auth/reset-password', [
            'token' => (string) $r->route('token'),
            'email' => (string) $r->query('email', ''),
        ]));
        Fortify::verifyEmailView(fn (Request $r) => Inertia::render('auth/verify-email', ['status' => $r->session()->get('status')]));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));

        // Per account+IP and per IP: credential stuffing across many accounts is limited too (threat S1).
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(app(LoginRateLimiter::class)->throttleKeyFor($r)),
            Limit::perMinute(30)->by('ip:'.$r->ip()),
        ]);
        RateLimiter::for('two-factor', function (Request $r): Limit {
            $id = $r->session()->get('login.id');

            return Limit::perMinute(5)->by('2fa:'.(is_int($id) || is_string($id) ? $id : ''));
        });
    }
}
