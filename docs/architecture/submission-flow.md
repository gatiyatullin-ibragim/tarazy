# Submission flow

Status: **phase 0 draft**, the design that phase 4 implements and the chaos tests of phase 8 verify.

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

## Verdict priority (draft, fixed and tested in phase 3)

When several conditions hold for one test, the first match wins:
`IE` > `SV` > `MLE` > `OLE` > `TLE` > `RE` > checker (`WA` / `OK`).
Reason: a kernel-reported cause (seccomp kill, OOM kill, output cap) is a fact; a timeout is a limit we
imposed and may be the consequence of the first. `RE` comes before the checker because a crashed program's partial
output is not judged.
