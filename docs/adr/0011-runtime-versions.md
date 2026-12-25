# ADR-0011: Runtime versions and the upgrade rule

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
The brief says: use current stable versions, verified in official sources, pinned in lock files. Two runtimes
released a new major in the last six weeks, which changes the risk calculation.

Checked on 2026-12-24 against php.net, static.rust-lang.org, nodejs.org, Packagist, npm, crates.io and Docker Hub:

| Component | Latest stable | Note |
|---|---|---|
| PHP | 8.6.1 (17 Dec 2026); 8.5.14 on the previous branch | 8.6.0 GA was 19 Nov 2026 |
| Laravel | 13.49.0 (22 Dec 2026), requires PHP ^8.3 | bug fixes to Q3 2027, security fixes to Q1 2028 |
| PostgreSQL | 19.0 (Nov 2026); 18.7 on the previous major | |
| Rust | 1.100.1 | |
| Node.js LTS | 26.15.1 | |
| Redis / Valkey | Redis 8.12.2 (AGPL-3.0 tri-licence) / Valkey 9.2.2 (BSD-3) | |
| Caddy | 2.11.9 | |
| Grafana / Prometheus / Loki | 13.4.1 / 3.17.0 / 3.6.24 | Tempo and the OTel Collector are pinned in phase 8 |
| k6 | 1.8.3 | |
| Front end | React 19.3.1, TypeScript 7.1.2 (we use 6.0.3, see below), Tailwind 4.3.5, Vite 8.4.6, @inertiajs/react 3.12.0, CodeMirror 6 | |
| Rust crates | tokio 1.55, axum 0.8.9, redis 1.8.5, aws-sdk-s3 1.167 | pinned via `Cargo.lock` |

## Decision
- **PHP 8.6** (current stable). Fallback to 8.5 if a required extension (`redis`, `pcov`) has no 8.6 build in phase 2;
  the fallback is recorded here if used.
- **PostgreSQL 18.7**, not 19.0: a `.0` major has the least field exposure, and a later major upgrade is a planned
  `pg_upgrade`, which the restore drill rehearses anyway. Move to 19 at 19.2 or after phase 8, whichever is later.
- Container images are pinned by digest; Composer, npm and Cargo lock files are committed; the Rust toolchain is
  pinned in `rust-toolchain.toml`. Dependabot proposes updates in grouped weekly PRs.

## Phase 2 findings (2026-12-24)
What happened when the pinned versions met each other while building the skeleton:

| Finding | Consequence |
|---|---|
| PHP 8.6 stays: every extension Laravel and we need builds on `php:8.6.1-fpm-trixie` | no fallback to 8.5 |
| OPcache is compiled into PHP since 8.5; `docker-php-ext-install opcache` fails | not listed in the Dockerfile |
| `pecl` is not shipped in the 8.6 images | phpredis 6.4.0 is built from its GitHub tag tarball, SHA-256 pinned in the Dockerfile |
| `mbstring` is not compiled into the 8.6 base image | built with `libonig`; without it Laravel's console output fails |
| typescript-eslint 8.77 supports TypeScript `<6.1`; TypeScript 7.1 is the native (Go) compiler, not yet supported by the lint toolchain | **TypeScript 6.0.3**, move to 7.x when typescript-eslint supports it |
| No setup action offers PHP 8.6.1 yet | CI runs PHP inside the same image as local development |
| `pcov` (coverage) is not built yet | coverage report arrives with phase 4, recorded in KNOWN_LIMITATIONS |

## Phase 4 findings (2026-12-25)
| Finding | Consequence |
|---|---|
| pcov 1.0.12 does not compile on PHP 8.6 (`INI_STR` is gone); Xdebug 3.5.3 refuses PHP ≥ 8.6 | **Exception to "stable only":** Xdebug 3.6.0alpha1 (tag tarball, SHA-256 pinned) in a separate `coverage` image stage, used only by `make coverage` and the CI coverage step. Never in the web or worker images. Move to the first stable 3.6 or to pcov when either supports 8.6. |
| Playwright 1.66.1 image (digest pinned) and `@axe-core/playwright` 4.14.1 | browser tests run in that image on the Compose network (`scripts/e2e.sh`) |
| laravel/reverb 1.15.0, laravel-echo 2.6.5, pusher-js 8.6.0 | live updates; Reverb runs on the web side, the browser connects on the same origin through Caddy |
| redis-rs 1.8.5, ureq 3.6.0, hmac 0.13.0, sha2 0.11.3 in the worker | no AWS SDK: SigV4 is ~40 lines on each side (ADR-0010) |

## Price
- PHP 8.6 is five weeks old; we may hit extension or tool gaps first.
- Staying on PostgreSQL 18 means one major upgrade during the project's life.

## Revisit when
A pinned version leaves security support, or Dependabot shows a major update whose release has had two patch releases.
