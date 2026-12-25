# CLAUDE.md

Working notes for any Claude Code session on this repository. Read this, then `PROGRESS.md`, then the brief.

- **Brief (the full specification):** [docs/product/brief.md](docs/product/brief.md). Russian. It wins over this file.
- **Plan, ambiguities, risks, decisions (D1–D7 accepted 2026-12-24):** [docs/PLAN.md](docs/PLAN.md)
- **State of work:** [PROGRESS.md](PROGRESS.md), updated at the end of every working session.

## Rules that are easy to forget
- Work phase by phase (brief §14). Stop and wait for the owner after phase 0, after the three design directions,
  before making the repository public, and before every release.
- Never invent numbers. Unmeasured is written "not measured". Missed targets are reported as missed.
- No `TODO` in the main path, no empty `catch`, no skipped tests. Unfinished work goes to `docs/KNOWN_LIMITATIONS.md`.
- Conventional Commits, real dates. From phase 1 on: short branches, PRs, squash merge.
- Secrets never enter git, logs or chat. Only `.env.example` is committed.
- Commit identity in this repo: the GitHub no-reply address (repo-local `git config user.email`), not a personal address.
- Scope is brief §4. Anything else needs the owner's consent and goes to `docs/ROADMAP.md`.
- Technical docs, code and identifiers in English. `README.ru.md` mirrors the README.

## Commands
| Command | What it does | Exists since |
|---|---|---|
| `make doctor` | checks kernel, cgroups v2, namespaces, seccomp; on macOS runs the checks in the Lima VM or a privileged Docker container | phase 0 |
| `scripts/github-setup.sh` | idempotent GitHub settings: labels, milestones, repo options, ruleset | phase 0 |
| `make up` / `make down` / `make reset` | clean clone → running stack on :8080 (generates `.env`) / stop / stop and delete volumes | phase 2 |
| `make test` / `make lint` / `make fix` | Pest + frontend build / Pint, Larastan 9, ESLint / apply fixes | phase 2 |
| `make seed` | fictional demo accounts, password `DEMO_PASSWORD` from `.env` | phase 2 |
| `docker compose run --rm web php artisan tarazy:role <email> <role> [--revoke]` | grant or revoke a role (audited as console) | phase 2 |
| `make judge-lint` / `make judge-test` | rustfmt + clippy `-D warnings` / judge unit, property, contract tests | phase 3 |
| `make judge-hostile` | brief 6.5 hostile suite against a real `sandbox-runner` in a privileged container | phase 3 |
| `make judge-calibrate` / `make judge-shell` | timing spread (`RUNS=30`) / shell with the runner up, `judge run …` | phase 3 |
| `make e2e` | Playwright + axe (WCAG 2.2 AA) against the running stack, in the pinned Playwright image | phase 4 |
| `make chaos` / `make reconcile` | SIGKILL each pipeline service mid-run and check nothing is lost or duplicated / the reconciliation query | phase 4 |
| `make coverage` | Pest with Xdebug coverage; report in `web/storage/coverage` | phase 4 |
| `docker compose exec web php artisan tarazy:demo-submit <email> <slug> <lang> <file> [--count=N]` | submit through the real intake (dev only) | phase 4 |
| `make demo-check` | package check of the 12 demo problems through the running judges (CI runs it too) | phase 5 |
| `docker compose exec web php artisan tarazy:demo-problems [--only=slug] [--export=DIR]` | install demo packages (idempotent) / write them as zips | phase 5 |

## Layout (target; directories appear in the phase noted)
| Path | Contents | Phase |
|---|---|---|
| `web/` | Laravel 13 app; modules in `web/app/Modules/<Name>` with a public `Contracts/` namespace | 2 |
| `judge/` | Rust workspace: `sys` (all `unsafe`), `runner` (`sandbox-runner`), `judge` (CLI + pipeline); `worker` (4), `similarity` (7); `languages/*.toml` | 3 |
| `contracts/v1/` | JSON Schemas + shared fixtures for PHP↔Rust messages | 0 (draft), 2 |
| `deploy/` | Compose files, Caddy, systemd units, Grafana dashboards, alert rules | 2, 8 |
| `bench/` | k6 scenarios, chaos scripts, chart generation | 8 |
| `docs/` | architecture, ADRs, security, operations, product guides | 0 → |

## Module boundaries (web)
Allowed dependencies (enforced by a Pest architecture test from phase 2):
`Groups→Identity`, `Problems→Identity`, `Contests→Problems,Groups,Identity`, `Submissions→Problems,Contests`,
`Scoreboard→Contests,Submissions`, `Integrity→Submissions`; every module may call `Audit\Contracts\AuditLog`.
A module never touches another module's tables. A module that must react to another's changes declares an observer
interface in its own `Contracts` (`SubmissionObserver`, `ContestObserver`) and the listener implements it (ADR-0014).

## Judge boundaries
- `judge-worker` has no database credentials and no privileges.
- `sandbox-runner` is the only privileged process; its only input is a validated `RunSpec`.
- Every `unsafe` block lives in `judge/crates/sys` and has a `// SAFETY:` comment.

## Environment notes
- Development host is macOS on Apple silicon: no PHP/Composer/Rust on the host, everything runs in containers.
- Tests use the `tarazy_test` database; overrides in `phpunit.xml` are `<server … force="true">` because Compose env vars
  sit in `$_SERVER`, which Laravel reads first. With `<env>` the suite would wipe the development database.
- Login is throttled at 5/min per account+IP (successful attempts count too): browser scripts that sign in repeatedly
  must wait or use different demo accounts.
- The sandbox needs Linux: Lima VM (`scripts/doctor/lima.yaml`) or a privileged Docker Desktop container.
  arm64 timings are not comparable with x86_64 production.
- Judge containers: `judge/scripts/dev.sh [--privileged] <cmd>`; `scripts/in-container.sh` starts the runner first.
  Cargo caches live in the volumes `tarazy-cargo-registry` and `tarazy-cargo-target`.
- Seccomp denials show in `dmesg` as `audit: type=1326 … syscall=N` (inside the privileged container). aarch64 and
  x86_64 numbers differ; the x86_64 lists are exercised only by the CI `judge` job.
- Hostile tests run with `--test-threads=1`: the leftover checks assume only the test's own runs exist.
- Bind-mounted single files (Caddyfile, garage.toml) go stale after edits or `git checkout`: `docker compose up -d
  --force-recreate <service>`.
- Pest uses Redis database 15 for streams (`REDIS_STREAMS_DB` in `phpunit.xml`); the judges read database 0.
- Demo problems are packages in `web/database/demo/problems/<slug>/`; `tests.php` generates tests with a seeded PHP
  reference. Changing a generator changes the tests and makes the next install a new version.
- Trigger functions use `CREATE OR REPLACE FUNCTION`: `migrate:fresh` drops tables, not functions.
- After changing judge languages or the worker: `docker compose build sandbox-runner judge-worker` and recreate them;
  after PHP changes recreate `outbox-relay` and `result-consumer` (long-running).
- Demo accounts: `demo-student`, `demo-student02`, `demo-student03`, `demo-teacher`, `demo-admin` `@example.test`.
  `contest.spec.ts` signs in four of them (the teacher and three students) once each, and waits up to two minutes
  for the contest it creates to start (the server refuses a start in the past).
- After editing an unmerged migration: `php artisan migrate:rollback --step=N` then `migrate`, not `migrate:fresh`
  (keeps the accounts created by hand).
