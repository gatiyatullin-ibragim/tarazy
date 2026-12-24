# Architecture overview

Status: **phase 0 draft**. Nothing below is implemented yet; component names are the ones the code will use.

Tarazy is a modular Laravel monolith that owns all state, plus a Rust judge that owns nothing but CPU time.
They talk only through versioned messages in Redis Streams (`contracts/v1/`). The judge never sees the database.

## C1: context

```mermaid
flowchart LR
  student([Student])
  teacher([Teacher / jury])
  admin([Administrator])
  tarazy[[Tarazy]]
  mail[(SMTP relay)]
  student -- "solves problems, takes contests" --> tarazy
  teacher -- "writes problems, runs contests, rejudges" --> tarazy
  admin -- "users, roles, queue health" --> tarazy
  tarazy -- "verification, password reset" --> mail
```

## C2: containers

Two trust zones. The **web VM** holds every secret and all data. The **judge VM** runs hostile code and holds only
a Redis credential limited to the judge streams and a read-only key for test files.

```mermaid
flowchart LR
  subgraph webvm["Web VM: trusted"]
    caddy[Caddy TLS] --> web[web: Laravel + Inertia]
    caddy --> reverb[Reverb WebSocket]
    web --> pg[(PostgreSQL)]
    relay[outbox-relay] --> pg
    consumer[result-consumer] --> pg
    relay --> redis[(Redis Streams)]
    consumer --> redis
    web --> s3[(S3 storage: tests)]
  end
  subgraph judgevm["Judge VM: runs untrusted code"]
    worker[judge-worker] --> runner[sandbox-runner]
    sim[similarity-worker]
  end
  worker --> redis
  worker --> s3
  sim --> redis
```

| Container | Language | Owns | Talks to |
|---|---|---|---|
| web | PHP 8.6, Laravel 13 | HTTP, Inertia pages, REST `/api/v1`, all business rules | PostgreSQL, Redis (cache, rate limits), S3 (write) |
| reverb | PHP, Laravel Reverb | WebSocket fan-out | Redis pub/sub (horizontal scaling) |
| outbox-relay | PHP console | moving committed `outbox` rows into streams | PostgreSQL, Redis |
| result-consumer | PHP console | applying judge results, scoreboard update, broadcast | Redis, PostgreSQL, Reverb |
| judge-worker | Rust, Tokio | job lifecycle: fetch tests, compile, run, check, report | Redis, S3 (read only), sandbox-runner (unix socket) |
| sandbox-runner | Rust, minimal, no async runtime | one isolated process tree per request | kernel only |
| similarity-worker | Rust | token normalisation, winnowing, pair scores | Redis, S3 (read only) |
| PostgreSQL | | source of truth | |
| Redis | | job/result streams, cache, rate limits; not a source of truth | |
| S3 storage | | immutable test files and checker binaries keyed by SHA-256 | |

## C3: web components (modular monolith)

Each module lives in `web/app/Modules/<Name>` with a `Contracts/` namespace that is its only public surface.
An architecture test (Pest `arch()`) fails the build if a module imports another module's internals.

```mermaid
flowchart TB
  Identity
  Groups --> Identity
  Problems --> Identity
  Contests --> Problems
  Contests --> Groups
  Submissions --> Problems
  Submissions --> Contests
  Scoreboard --> Contests
  Scoreboard --> Submissions
  Integrity --> Submissions
  Audit
```

`Audit` has no arrows because every module writes to it through one interface (`AuditLog::record`), and it reads nothing.
Arrows are allowed dependencies; the graph must stay acyclic and the architecture test enforces exactly these edges.

| Module | Responsibility | Public interface (examples) |
|---|---|---|
| Identity | users, roles, sessions, 2FA, personal access tokens | `UserDirectory`, `Gate` policies |
| Groups | study groups and membership | `GroupMembership` |
| Problems | statements, versions, tests, checkers, package validation | `ProblemCatalog`, `PublishedVersion` |
| Contests | rules, schedule, participants, freeze, clarifications | `ContestClock`, `ContestRules` |
| Submissions | intake, idempotency, attempts, state machine, outbox | `SubmitSolution`, `AttemptResultApplier` |
| Scoreboard | incremental cells, full recompute, frozen projection | `Standings`, `ScoreboardProjector` |
| Integrity | similarity reports for human review | `SimilarityReports` |
| Audit | append-only journal of teacher and admin actions | `AuditLog` |

## C3: judge components

```mermaid
flowchart LR
  intake[stream reader + scheduler] --> job[job executor]
  job --> cache[test cache: SHA-256 verified]
  job --> client[runner client]
  client -- "unix socket, RunSpec JSON" --> runner[sandbox-runner]
  job --> publisher[result publisher]
  hb[heartbeat + reclaimer] --> intake
  http[Axum: /health /metrics]
```

The worker is unprivileged. The runner is the only privileged process; it accepts one `RunSpec`
(binary, argv, limits, read-only binds, stdin file), and returns a `RunReport` (exit, signal, CPU time,
wall time, memory peak, OOM flag, output sizes). It has no network access and no knowledge of problems,
users or verdicts beyond the raw report.

Language support is data: `judge/languages/<id>.toml` names the rootfs image, compile and run commands,
limits overrides and the seccomp profile for each stage. Adding a language does not change runner code.

## Why this shape

See the ADRs for the full trade-offs. In short:

- One monolith for business logic because one developer owns it and contests need cross-module transactions ([ADR-0001](../adr/0001-modular-monolith.md)).
- A separate Rust judge because isolation, resource accounting and latency need direct kernel control ([ADR-0002](../adr/0002-rust-judge.md)).
- Database first, queue second: the outbox makes "submission saved" and "job enqueued" one atomic fact ([ADR-0005](../adr/0005-transactional-outbox.md)).
