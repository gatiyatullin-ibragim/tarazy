<?php

declare(strict_types=1);

use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Contests\Providers\ContestsServiceProvider;
use App\Modules\Groups\Providers\GroupsServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Problems\Providers\ProblemsServiceProvider;
use App\Modules\Scoreboard\Providers\ScoreboardServiceProvider;
use App\Modules\Submissions\Providers\SubmissionsServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    IdentityServiceProvider::class,
    ProblemsServiceProvider::class,
    GroupsServiceProvider::class,
    ContestsServiceProvider::class,
    SubmissionsServiceProvider::class,
    ScoreboardServiceProvider::class,
];
