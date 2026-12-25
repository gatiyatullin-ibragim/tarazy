<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use Illuminate\Support\Facades\DB;

/**
 * Moves committed outbox rows to Redis Streams (ADR-0005). Rows are locked with SKIP LOCKED so several
 * relays can run; a crash after XADD and before COMMIT publishes a row twice, never zero times. The job
 * carries (submission_id, attempt_no), so the duplicate is harmless.
 */
final class OutboxRelay
{
    public function __construct(private readonly Streams $streams) {}

    /** Publishes up to $limit rows; returns how many. */
    public function publishBatch(int $limit = 100): int
    {
        return DB::transaction(function () use ($limit): int {
            /** @var list<object{id: int, stream: string, payload: string}> $rows */
            $rows = DB::select(
                'SELECT id, stream, payload::text AS payload FROM outbox WHERE published_at IS NULL ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED',
                [$limit],
            );
            if ($rows === []) {
                return 0;
            }
            foreach ($rows as $row) {
                $this->streams->add($row->stream, $row->payload);
            }
            $ids = array_map(fn (object $r): int => (int) $r->id, $rows);
            DB::table('outbox')->whereIn('id', $ids)->update(['published_at' => now()]);

            return count($rows);
        });
    }

    /** Published rows are kept for a while for inspection, then removed. */
    public function prune(int $days = 7): int
    {
        return DB::table('outbox')->whereNotNull('published_at')->where('published_at', '<', now()->subDays($days))->delete();
    }
}
