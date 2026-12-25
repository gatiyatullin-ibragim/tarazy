<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Console;

use App\Modules\Submissions\Services\ApplyOutcome;
use App\Modules\Submissions\Services\ResultApplier;
use App\Modules\Submissions\Services\Streams;
use App\Support\MessageValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Redis;
use Throwable;

/**
 * result-consumer: applies `results` (consumer group, acknowledged after commit) and forwards `progress`
 * (plain XREAD, lossy by design: nothing to acknowledge, nothing to keep after a crash).
 */
final class ResultsCommand extends Command
{
    protected $signature = 'tarazy:results {--consumer= : consumer name (default: host name)} {--once : drain and exit}';

    protected $description = 'Apply judge results and forward progress to the browser (long-running)';

    private const PARKED_STREAM = 'results.invalid';

    private const MAX_FAILURES = 5;

    private bool $stop = false;

    /** @var array<string, int> failures per entry id, to park a message that can never be applied */
    private array $failures = [];

    public function handle(Streams $streams, ResultApplier $applier, MessageValidator $validator): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stop = true;
        });
        $consumer = $this->option('consumer');
        $consumer = is_string($consumer) && $consumer !== '' ? $consumer : (gethostname() ?: 'web');
        $streams->ensureGroup(Streams::RESULTS, Streams::WEB_GROUP);
        // Creates the progress stream if no worker has written to it yet (XREAD on a missing key is fine,
        // XINFO is not).
        $streams->ensureGroup(Streams::PROGRESS, Streams::WEB_GROUP);
        $redis = $streams->client();
        $progressId = '$';
        $ownPending = true;
        $lastReclaim = 0;

        while (! $this->stop) {
            try {
                $entries = [];
                if ($ownPending) {
                    // After a restart or an error: our own unacknowledged results first.
                    $entries = $this->read($redis, $consumer, '0');
                    $ownPending = $entries !== [];
                }
                if ($entries === [] && time() - $lastReclaim >= 30) {
                    $lastReclaim = time();
                    $claimed = $redis->xAutoClaim(Streams::RESULTS, Streams::WEB_GROUP, $consumer, 60_000, '0-0', 50);
                    $entries = is_array($claimed) && is_array($claimed[1] ?? null) ? $claimed[1] : [];
                }
                if ($entries === []) {
                    $entries = $this->read($redis, $consumer, '>');
                }
                foreach ($entries as $id => $fields) {
                    if (! $this->handleResult($redis, $applier, $validator, (string) $id, $fields)) {
                        $ownPending = true;
                    }
                }
                $progressId = $this->forwardProgress($redis, $applier, $validator, $progressId, $entries === [] ? 250 : 0);
                if ($this->option('once') && $entries === [] && ! $ownPending) {
                    break;
                }
            } catch (Throwable $e) {
                report($e);
                $ownPending = true;
                sleep(1);
                $redis = $streams->client();
            }
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function read(Redis $redis, string $consumer, string $from): array
    {
        // Never blocks here: the loop blocks on the progress stream instead (at most 250 ms of result latency).
        $r = $redis->xReadGroup(Streams::WEB_GROUP, $consumer, [Streams::RESULTS => $from], 50);
        if (! is_array($r) || ! is_array($r[Streams::RESULTS] ?? null)) {
            return [];
        }
        /** @var array<string, mixed> $entries */
        $entries = $r[Streams::RESULTS];

        return $entries;
    }

    /** @return bool true if the entry was acknowledged (applied, ignored or parked) */
    private function handleResult(Redis $redis, ResultApplier $applier, MessageValidator $validator, string $id, mixed $fields): bool
    {
        $payload = is_array($fields) && is_string($fields['payload'] ?? null) ? $fields['payload'] : null;
        $data = $payload === null ? null : json_decode($payload);
        $error = $data === null ? 'no JSON payload' : $validator->check('judge-result', $data);
        if ($error !== null) {
            $this->park($redis, $id, (string) $payload, "schema: {$error}");

            return true;
        }
        try {
            /** @var array{submission_id: string, attempt_no: int, status: string, verdict: string, worker_id: string, finished_at: string, tests: list<array{ordinal: int, verdict: string, cpu_ms: int, wall_ms: int, memory_kib: int}>} $result */
            $result = json_decode((string) $payload, true, flags: JSON_THROW_ON_ERROR);
            $outcome = $applier->apply($result);
        } catch (Throwable $e) {
            $this->failures[$id] = ($this->failures[$id] ?? 0) + 1;
            if ($this->failures[$id] >= self::MAX_FAILURES) {
                $this->park($redis, $id, (string) $payload, $e->getMessage());
                unset($this->failures[$id]);

                return true;
            }
            report($e);

            return false;
        }
        $redis->xAck(Streams::RESULTS, Streams::WEB_GROUP, [$id]);
        unset($this->failures[$id]);
        Log::info('result', ['id' => $id, 'outcome' => $outcome->value, 'submission_id' => $result['submission_id'], 'attempt_no' => $result['attempt_no']]);
        if ($outcome === ApplyOutcome::Unknown) {
            Log::warning('result for an unknown submission or attempt', ['id' => $id, 'submission_id' => $result['submission_id']]);
        }

        return true;
    }

    /** A message that can never be applied: kept in results.invalid for inspection, acknowledged, logged. */
    private function park(Redis $redis, string $id, string $payload, string $reason): void
    {
        $redis->xAdd(self::PARKED_STREAM, '*', ['id' => $id, 'reason' => $reason, 'payload' => $payload]);
        $redis->xAck(Streams::RESULTS, Streams::WEB_GROUP, [$id]);
        Log::error('result parked in results.invalid', ['id' => $id, 'reason' => $reason]);
    }

    private function forwardProgress(Redis $redis, ResultApplier $applier, MessageValidator $validator, string $from, int $blockMs): string
    {
        $r = $blockMs > 0 ? $redis->xRead([Streams::PROGRESS => $from], 200, $blockMs) : $redis->xRead([Streams::PROGRESS => $from], 200);
        if (! is_array($r) || ! is_array($r[Streams::PROGRESS] ?? null)) {
            return $from === '$' ? $this->lastId($redis) : $from;
        }
        $last = $from;
        foreach ($r[Streams::PROGRESS] as $id => $fields) {
            $last = (string) $id;
            $payload = is_array($fields) && is_string($fields['payload'] ?? null) ? $fields['payload'] : '';
            $data = json_decode($payload);
            if ($data === null || $validator->check('judge-progress', $data) !== null) {
                Log::warning('invalid progress message dropped', ['id' => $id]);

                continue;
            }
            /** @var array{submission_id: string, attempt_no: int, stage: string, seq: int} $p */
            $p = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $applier->progress($p);
        }

        return $last;
    }

    /** Replaces '$' by the newest id once known, so that events arriving between two reads are not skipped. */
    private function lastId(Redis $redis): string
    {
        $info = $redis->xInfo('STREAM', Streams::PROGRESS);

        return is_array($info) && is_string($info['last-generated-id'] ?? null) ? $info['last-generated-id'] : '$';
    }
}
