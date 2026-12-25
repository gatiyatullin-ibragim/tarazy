<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Services;

use App\Modules\Contests\Contracts\ContestDirectory;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells open scoreboards that something changed; they reload through the API, which applies the audience rules.
 * The public channel is told only when the public projection actually changed, so the timing of hidden results
 * during a freeze does not leak either. Broadcasting is a convenience: failures are reported, never thrown.
 */
final class Live
{
    public function __construct(
        private readonly BroadcastManager $broadcast,
        private readonly ContestDirectory $contests,
        private readonly Container $container,
    ) {}

    public function changed(int $contestId): void
    {
        try {
            $contest = $this->contests->info($contestId);
            if ($contest === null) {
                return;
            }
            /** @var Broadcaster $connection */
            $connection = $this->broadcast->connection();
            $jury = $this->container->make(Standings::class)->board($contest, 'jury');
            $connection->broadcast(["private-contests.{$contest->publicId}.jury"], 'scoreboard.changed', ['v' => $jury['version']]);
            $public = $this->container->make(Standings::class)->board($contest, 'public');
            $hash = hash('sha256', json_encode([$public['contest'], $public['rows']], JSON_THROW_ON_ERROR));
            if (Cache::get("scoreboard:{$contestId}:public-hash") !== $hash) {
                Cache::put("scoreboard:{$contestId}:public-hash", $hash, 86400);
                $connection->broadcast(["private-contests.{$contest->publicId}.public"], 'scoreboard.changed', ['h' => substr($hash, 0, 12)]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
