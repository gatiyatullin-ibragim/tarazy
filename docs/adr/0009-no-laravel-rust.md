# ADR-0009: Not using Laravel Rust

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
Laravel published "Laravel for Rust" as a beta on 1 December 2026: Laravel conventions on top of Axum and Tokio.
Its documentation warns that releases before 1.0 may change APIs and configuration. It is tempting to use it for
the judge-worker or to move the web tier onto it.

## Options
1. **Laravel Rust for the judge-worker.** Familiar conventions; the worker needs no routing, sessions, ORM or views,
   only a stream client, an S3 client and two HTTP endpoints. A beta framework would be the largest dependency of the
   most security-sensitive component.
2. **Laravel Rust for the web tier.** Would replace mature Laravel 13 features we need (Fortify, Reverb, Sanctum,
   policies, queues) with beta equivalents, some missing (forward-only migrations at the time of the beta).
3. **Not using it.** Plain Tokio + Axum + focused crates in the judge; Laravel 13 (PHP) for the web.

## Decision
Option 3. The judge depends on small, stable crates; the web stays on Laravel 13 LTS-style support
(bug fixes to Q3 2027, security fixes to Q1 2028).

## Price
- Two ecosystems instead of one familiar API surface across PHP and Rust.
- If Laravel Rust matures quickly we may miss performance it offers on the web tier; we have no evidence we need it:
  the web targets in section 12 are measured in phase 8 before anything is rewritten.

## Revisit when
All of: Laravel Rust has a 1.0 release that has been stable for at least six months; it supports reversible
migrations, authentication with 2FA and WebSocket broadcasting at parity with what we use; and a phase 8
measurement shows the PHP web tier, not the database or the judge, is the bottleneck for a target we fail.
