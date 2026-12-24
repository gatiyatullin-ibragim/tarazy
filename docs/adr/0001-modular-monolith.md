# ADR-0001: Modular monolith for business logic

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
One developer, one university, contests of a few hundred people. Submitting, scoring and rejudging touch
submissions, contests and scoreboards in one transaction. The brief requires clear module boundaries.

## Options
1. **Microservices per domain.** Independent deploys and scaling; costs distributed transactions or sagas for every
   cross-domain write, network failure modes, and an operations load one person cannot carry.
2. **Plain Laravel app.** Fastest start; boundaries erode, and nothing stops `Scoreboard` from reading
   `Submissions` tables directly.
3. **Modular monolith.** One deployable, one database, modules with explicit public contracts, checked by tests.

## Decision
Option 3. Modules `Identity, Groups, Problems, Contests, Submissions, Scoreboard, Integrity, Audit` under
`web/app/Modules`. Each exposes a `Contracts` namespace; a Pest architecture test enforces the allowed dependency
graph in [overview.md](../architecture/overview.md). A module owns its tables; others read through its contracts.

## Price
- Discipline is enforced by a test, not by the network: a determined developer can still share a table via raw SQL.
  The architecture test also forbids `DB::table()` on another module's tables by name.
- One deploy unit: a bad web release affects everything except the judge.
- Contracts add indirection that a plain app would not have.

## Revisit when
Two modules need different scaling or release cadence that one deploy cannot serve (for example, the scoreboard
read path needs its own fleet above roughly 10× the target load), or a second team takes ownership of a module.
