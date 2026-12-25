# Submission flow

Status: **implemented in phase 4** (2026-12-25). The chaos script `scripts/chaos/kill.sh` (`make chaos`, CI job `e2e`)
checks the guarantees below with `SIGKILL`; phase 8 adds load. Differences from the phase 0 draft are listed at the end.

## Happy path

```mermaid
sequenceDiagram
  autonumber
  participant C as Client
  participant W as web
  participant DB as PostgreSQL
  participant R as outbox-relay
  participant S as Redis Streams
  participant J as judge-worker
  participant RC as result-consumer
  C->>W: POST /submissions (Idempotency-Key)
  W->>DB: tx: submission + attempt #1 + outbox row
  W-->>C: 202 queued (server time, queue position)
  R->>DB: lock unpublished outbox rows (SKIP LOCKED)
  R->>S: XADD jobs.contest | jobs.practice | jobs.rejudge
  R->>DB: mark published
  J->>S: XREADGROUP (weighted across the three streams)
  J->>S: progress per test (lossy stream)
  J->>S: XADD results (final)
  J->>S: XACK job (only after XADD succeeded)
  RC->>S: XREADGROUP results
  RC->>DB: tx: apply if attempt is current and not final, update scoreboard cells
  RC->>S: XACK result (after commit)
  RC-->>C: Reverb event after commit
```

## Delivery guarantees, step by step

| Step | Can fail by | Effect | Why it is safe |
|---|---|---|---|
| 2 | DB error | 5xx, nothing stored | one transaction |
| 3 | client retries | same submission returned | unique `(user_id, idempotency_key)`; a different body hash returns 409 |
| 5–6 | relay crashes after XADD, before commit | job published twice | the job carries `(submission_id, attempt_no)`; the result is applied once |
| 9–11 | worker killed mid-run | message stays pending | other workers `XAUTOCLAIM` it after `idle > 30 s`; heartbeats keep a live job's idle time low |
| 10–11 | crash between result XADD and job XACK | job re-run, second result | result-consumer ignores results for an attempt that is already final |
| 13 | consumer crashes before commit | result stays pending | re-delivered and applied once |
| 13 | stale attempt (rejudged meanwhile) | ignored | **fencing**: apply only if `attempt_no = submissions.current_attempt_no` |
| any | job delivered more than `N = 3` times | moved to `jobs.dead`, attempt gets `IE`, alert fires | `IE` never counts as an attempt in ICPC penalty or IOI score |

The heartbeat is `XCLAIM <stream> <group> <self> 0 <id> JUSTID`, which resets the idle timer of the worker's own
pending entry without re-delivering it. A worker that stops heartbeating loses its job to the reclaimer.

## Priorities and backpressure

- Three streams: `jobs.contest`, `jobs.practice`, `jobs.rejudge`. Each worker slot picks with a weighted
  round-robin (draft weights 6 : 3 : 1). An empty stream yields its turn, so rejudges progress at ≥ 10 % of
  capacity even during a contest, and get 100 % when nothing else is waiting. No starvation by construction.
- Custom runs ("run on my input") travel in the class of their context and have a separate per-user rate limit.
- Intake checks the consumer-group lag (`XINFO GROUPS`, cached for 1 s). Practice is refused first: above
  `PRACTICE_MAX_LAG` the user gets `503` with `Retry-After` and the honest position. Contest submissions are refused only
  above a much higher `CONTEST_MAX_LAG`, which is an alerting condition by itself.

## Submission states

The submission shows the state of its **current** attempt. A rejudge creates attempt `n+1` and moves the submission
back to `queued`; the old attempt keeps its result for the audit trail.

```mermaid
stateDiagram-v2
  [*] --> queued
  queued --> compiling: worker started
  compiling --> running: compiled
  compiling --> judged: CE
  running --> judged: verdict
  queued --> failed: dead letter
  compiling --> failed: platform error
  running --> failed: platform error
  judged --> queued: rejudge (new attempt)
  failed --> queued: rejudge or retry (new attempt)
  judged --> [*]
```

`failed` always carries verdict `IE`. Transitions are enforced twice: by an `enum` transition table in the
`Submissions` module and by a `CHECK`-backed trigger in PostgreSQL, and both are tested with every forbidden pair.

## As built in phase 4 (differences from the draft)

| Draft | Phase 4 | Why |
|---|---|---|
| `POST /submissions` answers `202` with JSON | `POST /problems/{slug}/submissions` answers a redirect to the submission page (Inertia); a retry with the same `Idempotency-Key` redirects to the same submission | the page is the client |
| progress read by a consumer group | `progress` is read with plain `XREAD` from the newest entry; nothing is acknowledged | progress is lossy by design; a consumer restart simply skips old events |
| lag cached for 1 s | `XINFO GROUPS` on the three job streams per practice submission | cheap at our rate; caching is phase 8 if measurements ask for it |
| `CONTEST_MAX_LAG` | phase 6: `CONTEST_MAX_LAG` (default 5000) against `PRACTICE_MAX_LAG` (500); a contest submission goes to `jobs.contest` with the contest's pinned problem version | practice is refused long before a contest is |
| scoreboard cells updated with the result | phase 6: `SubmissionObserver` implementations (Scoreboard's `Cells`) are called inside the result transaction (ADR-0014) | the scoreboard never disagrees with results |
| — | results that fail the schema, or fail to apply 5 times, are parked in `results.invalid` and acknowledged, with an error log | one poisoned message must not block the stream |
| — | the browser gets `submission.progress` and `submission.updated` on `private-submissions.{id}`; after subscribing it re-reads the page once, and polls every 5 s while unfinished | a verdict published before the subscription is not lost; the database stays the truth |
| — | a redelivered job's progress starts at `seq = deliveries × 10⁶`, so the page restarts the scale instead of mixing two runs | |

Reconciliation (`php artisan tarazy:reconcile`, `make reconcile`) checks: no unpublished outbox rows, no unfinished
submissions older than `--idle`, the submission equals its current attempt, gapless test results, judged attempts have
results. Exit code 1 if any count is not zero.

## Rejudge as built in phase 6 (ADR-0014)

The state diagram above shows a rejudge that moves the submission back to `queued`. Contests do it differently, so
that the jury sees the result before anyone else:

1. `POST /teach/contests/{id}/rejudge` creates a `rejudge_batches` row and, for every final submission of the chosen
   problems, a background attempt `n+1` with `rejudge_batch_id` set and the problem version to judge, plus an outbox
   row for `jobs.rejudge`. The submission keeps `current_attempt_no = n`: participants, the scoreboard and the API
   still see attempt `n`.
2. The result consumer stores the result on attempt `n+1` only. Fencing still applies: a result for a cancelled batch,
   or for an attempt that is no longer the newest, is Stale.
3. The preview compares attempt `n` with `n+1` per submission and the standings computed from both fact sets.
4. `POST …/rejudge/{batch}/apply` with `confirm` accepted: refused until every item is final; then, in one
   transaction, `current_attempt_no` moves to `n+1` for every item whose new result is not IE, the replaced results
   are kept in the batch, the scoreboard is recomputed and the action is audited. The status trigger allows any
   transition on `submissions` when `current_attempt_no` increases.
5. `tarazy:reconcile` gained `rejudge_attempts_not_final`: background attempts of running batches that are not final.

## Verdict priority (draft, fixed and tested in phase 3)

When several conditions hold for one test, the first match wins:
`IE` > `SV` > `MLE` > `OLE` > `TLE` > `RE` > checker (`WA` / `OK`).
Reason: a kernel-reported cause (seccomp kill, OOM kill, output cap) is a fact; a timeout is a limit we
imposed and may be the consequence of the first. `RE` comes before the checker because a crashed program's partial
output is not judged.
