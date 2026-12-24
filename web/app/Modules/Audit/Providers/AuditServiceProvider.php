<?php

declare(strict_types=1);

namespace App\Modules\Audit\Providers;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Audit\Services\DatabaseAuditLog;
use Illuminate\Support\ServiceProvider;

final class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuditLog::class, DatabaseAuditLog::class);
    }
}
