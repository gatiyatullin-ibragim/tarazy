<?php

declare(strict_types=1);

namespace App\Modules\Problems\Console;

use App\Modules\Problems\Services\DemoProblems;
use Illuminate\Console\Command;

final class DemoProblemsCommand extends Command
{
    protected $signature = 'tarazy:demo-problems';

    protected $description = 'Install the original demo problems and upload their tests to object storage (idempotent)';

    public function handle(DemoProblems $demo): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to install demo problems in production.');

            return self::FAILURE;
        }
        foreach ($demo->install() as $slug) {
            $this->line("installed {$slug}");
        }

        return self::SUCCESS;
    }
}
