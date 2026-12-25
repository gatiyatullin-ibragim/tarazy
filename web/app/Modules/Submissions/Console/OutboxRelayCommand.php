<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Console;

use App\Modules\Submissions\Services\OutboxRelay;
use Illuminate\Console\Command;
use Throwable;

final class OutboxRelayCommand extends Command
{
    protected $signature = 'tarazy:outbox-relay {--once : publish what is pending and exit}';

    protected $description = 'Publish committed outbox rows to Redis Streams (long-running)';

    private bool $stop = false;

    public function handle(OutboxRelay $relay): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stop = true;
        });
        $lastPrune = 0;
        while (! $this->stop) {
            try {
                $n = $relay->publishBatch();
                if (time() - $lastPrune > 600) {
                    $relay->prune();
                    $lastPrune = time();
                }
            } catch (Throwable $e) {
                // Postgres or Redis unavailable: nothing was marked published, so nothing is lost; retry.
                report($e);
                $n = 0;
                sleep(1);
            }
            if ($this->option('once') && $n === 0) {
                break;
            }
            if ($n === 0) {
                usleep(200_000);
            }
        }

        return self::SUCCESS;
    }
}
