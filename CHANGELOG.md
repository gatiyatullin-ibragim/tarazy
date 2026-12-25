# Changelog

Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [SemVer](https://semver.org/).

## [Unreleased]
### Added
- Phase 6 contests: ICPC and IOI rules (subtask points), groups, participants with extra time, pinned problem
  versions, problems hidden from the catalogue for contests, freeze now / end now / unfreeze, announcements and
  questions to the jury, contest priority with `CONTEST_MAX_LAG`, every jury action audited.
- Live scoreboard that never shows frozen results to participants (API, page, HTML, WebSocket), with the
  participant's own live row; CSV export with formula escaping.
- Rejudge with a preview of changed verdicts and places, applied only after a separate confirmation (ADR-0014).
- Scoreboard property test (incremental equals full recompute) and the contest browser test `contest.spec.ts`.
- Phase 5 problems: versions with immutable published versions, teacher pages (create, zip import, editor with live
  Markdown + formula preview, tests, samples, subtasks, author solutions), teacher-written C++ checkers in the
  sandbox, test validators, package check on the judges before publication, audit of every teacher action.
- Catalogue search and filters (topic, difficulty, solved), statements as sanitised HTML with MathML formulas.
- Twelve original demo problems as packages (`make demo-check` verifies them); `docs/product/problem-format.md`;
  contract `problem-package`.
- Phase 4 end-to-end path: submit from the problem page, transactional outbox, Redis Streams with priorities,
  `judge-worker` (Rust) with heartbeats, reclaim and dead letters, result consumer with fencing and at-most-once
  application, live verdict over Reverb with polling fallback; submission list and page with the test scale.
- Minimal problems catalogue with three original demo problems; tests stored content-addressed in Garage.
- `tarazy:reconcile`, chaos script `scripts/chaos/kill.sh` (`make chaos`), browser suite with axe (`make e2e`),
  PHP coverage report (`make coverage`); CI job `e2e`.
- Phase 3 sandbox: `sandbox-runner` (Rust) with user/pid/mount/net/ipc/uts/cgroup namespaces, read-only root via
  `pivot_root`, tmpfs work directory, seccomp allow-lists per language and stage, cgroups v2 limits and accounting,
  rlimits, clean environment, cleanup after crashes.
- `judge` command-line tool: `judge run` (compile once, run every test, built-in checkers, verdict priority,
  near-limit reruns), `judge calibrate`, `judge languages`. Languages: C++20 (GCC 14.2), Python 3.13.
- Brief 6.5 hostile suite (19 cases), run in CI on x86_64 by the new `judge` job behind `ci-gate`.
- Contracts `run-spec` and `run-report` with fixtures, checked by PHP, Python and Rust.
- Phase 2 skeleton: Laravel 13 on PHP 8.6, Inertia 3 + React 19 + TypeScript (strict) + Tailwind 4 with design tokens of direction A.
- Sign-up, sign-in, e-mail verification, password reset, TOTP two-factor protection with recovery codes (Fortify).
- Roles student / teacher / administrator, role management page, `tarazy:role` console command; every change audited.
- Append-only audit log enforced by PostgreSQL triggers.
- Strict Content-Security-Policy with per-request nonces; Russian and English interface, Kazakh wired with English fallback.
- `make up` from a clean clone: PostgreSQL 18.7, Valkey 9.2.2, Garage 2.6.0, Mailpit, Caddy, PHP-FPM.
- Message contracts v1 (job, result, progress) with valid and invalid fixtures, checked by PHP and Python validators.
- CI: PHP, frontend, contracts, security (gitleaks, composer/npm audit, actionlint) behind one required check `ci-gate`.

### Changed
- Contract `judge-job` v1: `kind` is `judge | custom_run | validate`; a custom checker is `language` + `source_sha256`
  (was `binary_sha256`). Nothing was deployed with the old shape.
- Problem page and contest problem page share one component; the teacher area has tabs (problems, contests, groups).

### Fixed
- Practice jobs were sent with `stop_on_first_failure = false` since phase 5, so the judge ran every test after the
  first failure; the intake now sets `kind` explicitly.

### Phase 0–1
- Plan, architecture diagrams, ADR 0001–0012, threat model, `make doctor`, three design directions; direction A chosen.
