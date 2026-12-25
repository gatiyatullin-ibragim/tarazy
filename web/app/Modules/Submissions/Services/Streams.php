<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use Illuminate\Redis\RedisManager;
use Redis;
use RuntimeException;

/**
 * Redis Streams shared with judge-worker (docs/architecture/submission-flow.md). Names are fixed by the
 * contract with the worker; the `streams` connection has no key prefix.
 */
final class Streams
{
    public const JOBS = ['contest' => 'jobs.contest', 'practice' => 'jobs.practice', 'rejudge' => 'jobs.rejudge'];

    public const RESULTS = 'results';

    public const PROGRESS = 'progress';

    public const WORKER_GROUP = 'judges';

    /** Consumer group of the web side on `results` and `progress`. */
    public const WEB_GROUP = 'web';

    public function __construct(private readonly RedisManager $redis) {}

    public function client(): Redis
    {
        $client = $this->redis->connection('streams')->client();
        if (! $client instanceof Redis) {
            throw new RuntimeException('the streams connection must use phpredis');
        }

        return $client;
    }

    public function add(string $stream, string $payload): string
    {
        $id = $this->client()->xAdd($stream, '*', ['payload' => $payload]);
        if (! is_string($id) || $id === '') {
            throw new RuntimeException("XADD {$stream} failed");
        }

        return $id;
    }

    /** Creates a group reading from the start (idempotent). */
    public function ensureGroup(string $stream, string $group): void
    {
        try {
            $this->client()->xGroup('CREATE', $stream, $group, '0', true);
        } catch (\RedisException $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
        // phpredis may also report BUSYGROUP through getLastError() instead of throwing.
        $this->client()->clearLastError();
    }

    /**
     * Entries not yet acknowledged by the worker group, summed over the three job streams (backpressure).
     */
    public function jobLag(): int
    {
        $lag = 0;
        foreach (self::JOBS as $stream) {
            $groups = $this->client()->xInfo('GROUPS', $stream);
            if (! is_array($groups)) {
                continue;
            }
            foreach ($groups as $g) {
                if (is_array($g) && ($g['name'] ?? null) === self::WORKER_GROUP) {
                    // `lag` is null when Redis cannot compute it (after XDEL/trimming); then count what is pending.
                    $lag += (is_numeric($g['lag'] ?? null) ? (int) $g['lag'] : 0) + (is_numeric($g['pending'] ?? null) ? (int) $g['pending'] : 0);
                }
            }
        }

        return $lag;
    }
}
