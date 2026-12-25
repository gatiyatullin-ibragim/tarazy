<?php

declare(strict_types=1);

namespace App\Modules\Problems\Console;

use App\Modules\Problems\Services\DemoProblems;
use App\Modules\Problems\Services\Package\InvalidPackage;
use Illuminate\Console\Command;

final class DemoProblemsCommand extends Command
{
    protected $signature = 'tarazy:demo-problems {--only=* : slugs} {--export= : write the packages as zip files to this directory instead}';

    protected $description = 'Install the original demo problems (idempotent) or export them as zip packages';

    public function handle(DemoProblems $demo): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to install demo problems in production.');

            return self::FAILURE;
        }
        try {
            $export = $this->option('export');
            if (is_string($export) && $export !== '') {
                if (! is_dir($export) && ! mkdir($export, 0o755, true)) {
                    $this->error("cannot create {$export}");

                    return self::FAILURE;
                }
                $demo->export($export);
                $this->line('exported '.count($demo->slugs())." packages to {$export}");

                return self::SUCCESS;
            }
            /** @var list<string> $only */
            $only = (array) $this->option('only');
            foreach ($demo->install($only) as $slug => $what) {
                $this->line("{$what} {$slug}");
            }
        } catch (InvalidPackage $e) {
            $this->error('invalid demo package: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
