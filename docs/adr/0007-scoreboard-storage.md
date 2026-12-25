# ADR-0007: Scoreboard as incrementally maintained cells

- Status: accepted (owner approved phase 0 on 2026-12-24); amended by [ADR-0014](0014-contest-scoreboard-and-rejudge.md)
  (cells keep per-submission facts, observers instead of direct calls, rejudge through shadow attempts, cache keyed
  by a per-contest version)
- Date: 2026-12-24

## Context
Target: 1 000 scoreboard reads per second with p95 < 150 ms, live updates, freeze that must not leak through API,
WebSocket or HTML, and an incremental result equal to a full recompute (property test).

## Options
1. **Compute on read** from submissions. Always correct; an aggregate over all contest submissions per request is too
   slow at the target rate, and frozen filtering is easy to forget in one code path.
2. **Event-sourced standings in Redis.** Fast; a second source of truth, hard to reconcile after a rejudge.
3. **Cells in PostgreSQL** (`participant × problem`), updated in the same transaction as the result, plus a cached
   rendered snapshot per contest and per audience.

## Decision
Option 3. `scoreboard_cells` holds both live and frozen fields. The result transaction updates the cell, bumps
`contests.scoreboard_version`, and after commit renders two JSON snapshots into Redis: `jury` (live) and `public`
(frozen fields only). All readers (Inertia page, `/api/v1`, Reverb payloads) go through `Standings::forAudience()`,
which can only return the snapshot matching the viewer's audience. A cache miss rebuilds from cells.

A pure function `Scoreboard::recompute(contest)` builds the same cells from submissions. The property test applies
random event sequences (results, rejudges, freeze, out-of-order delivery, duplicates) incrementally and compares
with `recompute`. Rejudge and unfreeze use `recompute`.

## Price
- Write amplification: every result touches a cell and invalidates a snapshot.
- Two implementations of the rules (incremental and full) must be kept equal; the property test is the only thing
  that guarantees it, so it must run in CI.
- Snapshot rebuild under a burst is a thundering-herd risk; a per-contest lock and a short coalescing window (draft
  250 ms) bound it. Whether that meets the 500 ms verdict-delivery target is measured in phase 8.

## Revisit when
Contests exceed roughly 5 000 participants, where rendering a full snapshot per change becomes the bottleneck and
row-level diffs to clients pay off.
