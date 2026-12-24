# ADR-0005: Transactional outbox

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
Accepting a submission writes to PostgreSQL and enqueues a job in Redis. Two systems, no shared transaction.
Writing to Redis after commit loses the job if the process dies in between; writing before commit can enqueue a
job for a submission that was rolled back.

## Options
1. **Dual write** (commit, then XADD). Simple; loses jobs on crash. Unacceptable: the brief requires zero losses.
2. **Change data capture** (logical replication, Debezium). No application code for publishing; one more system and
   replication slots to watch on a small deployment.
3. **Transactional outbox.** Insert an `outbox` row in the same transaction; a relay publishes committed rows and marks
   them. Duplicates possible, losses not.

## Decision
Outbox. `outbox-relay` is a Laravel console process: `SELECT … WHERE published_at IS NULL ORDER BY id LIMIT 100
FOR UPDATE SKIP LOCKED`, `XADD` each, `UPDATE published_at`, commit. `LISTEN/NOTIFY` wakes it immediately on insert;
a 1 s poll is the fallback. Several relays can run safely thanks to `SKIP LOCKED`.
The same outbox carries rejudge jobs and similarity jobs.

## Price
- At-least-once publishing: a relay crash after `XADD` and before commit publishes again. Consumers must be idempotent
  (ADR-0006).
- One more process to run and monitor; outbox lag is an SLI.
- Published rows must be pruned (daily job, keep 7 days for debugging).

## Revisit when
Outbox throughput becomes a bottleneck (not expected below thousands of rows per second), or CDC is introduced for
another reason and can carry these events too.
