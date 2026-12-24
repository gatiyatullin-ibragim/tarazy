# Architecture decision records

Each record states the context, the options considered, the choice, **the price we pay** and the condition under
which the decision should be revisited. Status values: `proposed` (phase 0 draft), `accepted`, `superseded by ADR-NNNN`.

| # | Decision | Status |
|---|---|---|
| [0001](0001-modular-monolith.md) | Modular monolith for business logic | proposed |
| [0002](0002-rust-judge.md) | Separate judge in Rust | proposed |
| [0003](0003-own-sandbox.md) | Own sandbox instead of isolate, nsjail, gVisor or Firecracker | proposed |
| [0004](0004-redis-streams.md) | Redis Streams instead of RabbitMQ or Kafka | proposed |
| [0005](0005-transactional-outbox.md) | Transactional outbox | proposed |
| [0006](0006-delivery-idempotency.md) | At-least-once delivery, exactly-once effect, fencing | proposed |
| [0007](0007-scoreboard-storage.md) | Scoreboard as incrementally maintained cells | proposed |
| [0008](0008-inertia.md) | Inertia instead of a separate SPA | proposed |
| [0009](0009-no-laravel-rust.md) | Not using Laravel Rust | proposed |
| [0010](0010-object-storage.md) | Object storage for test files | proposed |
| [0011](0011-runtime-versions.md) | Runtime versions and the upgrade rule | proposed |

Template: [0000-template.md](0000-template.md).
