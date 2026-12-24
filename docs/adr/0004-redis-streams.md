# ADR-0004: Redis Streams instead of RabbitMQ or Kafka

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
We need durable job delivery with acknowledgement, re-delivery of jobs whose worker died, a delivery count for
dead-lettering, priorities, and a result channel back. The volume is small: hundreds of submissions per minute at peak.
Redis is already needed for cache, sessions, rate limits and Reverb scaling.

## Options
1. **RabbitMQ.** Real priorities, per-message acks, dead-letter exchanges built in. One more stateful broker to
   operate and monitor; quorum queues to be durable; one more credential on the judge VM.
2. **Kafka.** Ordered log, replay, very high throughput. Partition-level, not per-message, acknowledgement: a slow
   job blocks its partition unless we build our own pending tracking. Heavy for two VMs.
3. **Redis Streams with consumer groups.** Per-message `XACK`, a pending entries list with idle time and delivery
   count, `XAUTOCLAIM` for stuck jobs, `XINFO GROUPS` lag for backpressure. Same server we already run.

## Decision
Redis Streams. Streams `jobs.contest`, `jobs.practice`, `jobs.rejudge`, `jobs.dead`, `results`, `progress`.
Priorities via weighted polling in the worker (no native priority). Persistence: AOF with `appendfsync everysec`.

Redis is **not** the source of truth: if Redis loses data, every non-final attempt in PostgreSQL can be re-enqueued
from the outbox (`published_at` reset) by an idempotent recovery command.

The server is **Valkey 9.2** (BSD-3-Clause), chosen over Redis 8 (AGPL-3.0 tri-licence) by the owner on 2026-12-24
(PLAN.md D3). Both speak the same Streams protocol; the code and the docs say "Redis Streams" for the protocol and
do not depend on which server runs it.

## Price
- Priorities and starvation protection are our code, not the broker's.
- `appendfsync everysec` can lose up to about a second of stream writes on a crash; covered by outbox recovery, which
  we must build and test.
- No per-message TTL or delayed delivery; retries with backoff are our code.

## Revisit when
Sustained load needs more than one Redis primary for streams, or we need cross-datacenter replication of jobs,
or a second consumer type needs replay of history (then Kafka's log semantics pay for themselves).
