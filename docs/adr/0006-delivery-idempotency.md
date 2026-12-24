# ADR-0006: At-least-once delivery, exactly-once effect, fencing

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
Workers crash, Redis re-delivers, relays duplicate, clients retry. The brief demands zero lost and zero duplicated
submissions and that an old attempt never overwrites a newer one.

## Options
1. **Exactly-once delivery.** Not available from any of the brokers considered without distributed transactions.
2. **At-most-once.** Loses work on crash.
3. **At-least-once with idempotent effects** keyed by business identity.

## Decision
Option 3, with three keys:

| Duplicate source | Key | Effect |
|---|---|---|
| client retry | `(user_id, Idempotency-Key)` + `request_sha256` | same submission returned; different body → `409 Conflict` (Problem Details) |
| relay or Redis re-delivery, worker re-run | `(submission_id, attempt_no)` | first final result wins; later ones are logged and acknowledged |
| rejudge racing an old run | fencing token `attempt_no` | result applied only if `attempt_no = submissions.current_attempt_no` |

The worker acknowledges a job only after its final result is in the `results` stream. The consumer acknowledges a
result only after its database transaction commits. A job delivered more than 3 times goes to `jobs.dead`; a
`failed`/`IE` result is applied for it, and an alert fires. `IE` never counts against the participant.

## Price
- Each consumer must be written and tested for duplicates: contract tests include "same result twice" and
  "old attempt after new" cases; chaos tests in phase 8 do it under load.
- A job may run twice and consume judge capacity twice in rare cases.
- The reconciliation check (every accepted submission has exactly one final current attempt) is a query we must keep
  fast enough to run after each chaos scenario.

## Revisit when
A broker with transactional consume-and-produce becomes part of the stack for another reason.
