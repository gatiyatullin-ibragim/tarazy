# Architecture decision records

Each record states the context, the options considered, the choice, **the price we pay** and the condition under
which the decision should be revisited. Status values: `proposed` (phase 0 draft), `accepted`, `superseded by ADR-NNNN`.

| # | Decision | Status |
|---|---|---|
| [0001](0001-modular-monolith.md) | Modular monolith for business logic | accepted |
| [0002](0002-rust-judge.md) | Separate judge in Rust | accepted |
| [0003](0003-own-sandbox.md) | Own sandbox instead of isolate, nsjail, gVisor or Firecracker | accepted |
| [0004](0004-redis-streams.md) | Redis Streams instead of RabbitMQ or Kafka | accepted |
| [0005](0005-transactional-outbox.md) | Transactional outbox | accepted |
| [0006](0006-delivery-idempotency.md) | At-least-once delivery, exactly-once effect, fencing | accepted |
| [0007](0007-scoreboard-storage.md) | Scoreboard as incrementally maintained cells | accepted, amended by 0014 |
| [0008](0008-inertia.md) | Inertia instead of a separate SPA | accepted |
| [0009](0009-no-laravel-rust.md) | Not using Laravel Rust | accepted |
| [0010](0010-object-storage.md) | Object storage for test files | accepted |
| [0011](0011-runtime-versions.md) | Runtime versions and the upgrade rule | accepted |
| [0012](0012-design-direction.md) | Interface direction "Прибор" | accepted |
| [0013](0013-problem-versions-and-package-check.md) | Problem versions, teacher checkers, package check | accepted |
| [0014](0014-contest-scoreboard-and-rejudge.md) | Contest scoreboard from submission facts, rejudge with preview | accepted |

Template: [0000-template.md](0000-template.md).
