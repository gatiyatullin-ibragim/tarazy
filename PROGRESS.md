# Progress

## Current phase: 3 (sandbox and judge CLI) done; next is phase 4

Phase 0 approved by the owner on 2026-12-24 with decisions D1–D7 as recommended (PLAN.md §5).

### Done (2026-12-24)
- Read the brief; ambiguities A1–A13 are listed in `docs/PLAN.md`.
- Checked the environment and current stable versions in official registries (ADR-0011).
- `make doctor` written and run: passes in a privileged Docker Desktop container on kernel 7.0.14 (arm64).
  It also found and fixed its own first bug: child cgroups have no `memory.*` files until the parent enables the
  controller, which a non-root cgroup can do only while it has no processes. The runner must use the same layout.
- Architecture drafts: C4 overview, submission flow with states, data model with invariants, failure modes.
- ADR drafts 0001–0011, STRIDE threat model, contract schema drafts for job and result.
- Private GitHub repository `tarazy` created; settings, topics, 16 labels, 11 milestones and the `main` ruleset
  applied by `scripts/github-setup.sh` (idempotent, re-run checked). From now on every change goes through a PR.

### Phase 1 (2026-12-24): done, owner chose A with borrowings from B and C (ADR-0012)
- Three directions of the submission page in `docs/design/phase-1/`: A Прибор, B Протокол, C Пульт.
  Static prototypes with a scripted "live" run (`shared/sim.js`), the test scale as SVG, light and dark themes.
- Fonts checked for Kazakh letters and licences: kept Geologica, Golos Text, Inter Tight, Geist Mono, Roboto Mono,
  Fira Code (OFL, no reserved names); rejected JetBrains Mono, Manrope, Space Grotesk, Martian Mono (missing letters)
  and IBM Plex, Source Code Pro, PT Mono (reserved font names forbid subsetting under the same name).
- Screenshots in `docs/design/phase-1/screens/` taken with Playwright 1.66.1 in Docker.
- Recommendation: A, with B's one-sentence summary and C's wall-time and limit-share columns.

### Phase 2 (2026-12-24): skeleton
- PHP 8.6.1 image (phpredis from a pinned tarball, mbstring, no pecl), Laravel 13.49, Fortify, Inertia 3, React 19,
  TypeScript 6.0.3 strict, Tailwind 4 with direction A tokens and local fonts.
- Modules `Identity` and `Audit` with public `Contracts`; Pest architecture test for the allowed edges.
- Sign-up, sign-in, e-mail verification, password reset, TOTP 2FA with recovery codes, password confirmation for
  security settings; roles with audited grant/revoke; `tarazy:role` for the first administrator.
- Append-only `audit_log` (PostgreSQL triggers), citext e-mail, CHECK constraints, random 26-char public ids.
- CSP with nonces, no `unsafe-inline`; ru and en strings, kk wired with English fallback; light and dark theme.
- `make up` from a clean clone: PostgreSQL 18.7, Valkey 9.2.2, Garage 2.6.0, Mailpit 1.35.1, Caddy 2.11.9, PHP-FPM.
- Contracts v1: job, result, progress, 25 fixtures; checked by PHP (opis) and Python (check-jsonschema).
- CI: php, frontend, contracts, security (gitleaks, composer/npm audit, actionlint) → required `ci-gate`.
  Actions pinned by SHA, `contents: read`. Dependabot weekly, grouped.
- Checked: 88 Pest tests, Larastan level 9, Pint, tsc, ESLint, both contract validators, actionlint;
  pages by hand in Playwright (light, dark, 390 px).

- Merged as PR #4. Gaps tracked in issues #5–#9 and `docs/KNOWN_LIMITATIONS.md`.

### Repository made public (2026-12-24, owner's consent)
- gitleaks 8.30.1 over the full history: no leaks; `.env` was never committed.
- Merge commits #1–#4 carried the owner's university e-mail (GitHub web merge). They were rewritten on `main` to the
  noreply address (content, messages and dates unchanged; ruleset disabled for the force-push only). GitHub's
  `refs/pull/1-4/head` still reach the old commits; the owner accepted that. The owner's e-mail is now private on GitHub.
- Enabled: secret scanning, push protection, Dependabot alerts, private vulnerability reporting. No self-hosted runners.

### Phase 3 (2026-12-24): sandbox and `judge` CLI
- Rust 1.100.1 workspace `judge/`: `sys` (every `unsafe`, each with `SAFETY`), `runner` (`sandbox-runner`),
  `judge` (CLI and pipeline). Layers, seccomp policy, verdict priority, rerun rule: `docs/security/sandbox.md`.
- Languages: `cpp20-gcc` (g++ 14.2 `-std=gnu++20 -O2`), `python3` (3.13, syntax check as compile stage).
- Hostile suite (brief 6.5): **19 of 19 pass** on Docker Desktop arm64 (kernel 7.0.14), about 25 s. Each case checks
  the verdict, no leftover processes, cgroups, directories or mounts, and a concurrent A+B neighbour that stays correct.
  It includes `kill -9` of the runner mid-run and the restart cleanup.
- Found by the suite and fixed: init ran with an unmapped uid until it switched to uid 0 inside; `bash` and glibc NSS
  call `socket` (compile profile now answers `EACCES`); a restarted runner nested a new cgroup hierarchy under
  `supervisor/` and missed stale runs; EBUSY race enabling controllers; a failed case leaked its neighbour into the
  next case (test harness); compile log could exceed the 16 KiB contract by the truncation note.
- Calibration (arm64 VM, 30 × 500 ms): median CPU 486.2 ms, p95 505.5, max 608.6 (one outlier), CV 4.6 %;
  an earlier quiet series had CV 0.08 %. Raw data in `bench/calibration/`. x86_64 production: not measured.
- 27 unit/property/contract tests; contracts `run-spec`, `run-report` with 21 fixtures, checked by PHP, Python, Rust.
- CI job `judge` (x86_64 hosted runner): fmt, clippy `-D warnings`, tests, hostile suite, calibration; behind `ci-gate`.
  First run: 17/19 on x86_64 (bash calls `getpgrp`, which aarch64 does not have); fixed, then **19/19 on x86_64**
  (AMD EPYC 9V74, kernel 7.0.0-azure, 28.6 s). CI calibration 20 × 500 ms: median 459.0 ms, max 481.9, CV 1.14 %.
- Merged as PR #11.

### Next: phase 4
- End-to-end path: outbox → Redis Streams → `judge-worker` → `sandbox-runner` → results → live updates.
  Done when `kill -9` of a worker does not lose a submission. Issues #5 (coverage) and #6 (E2E + axe) belong here.

### Open questions
- Whether a rented x86_64 VM will be available for phase 8 measurements (asked in phase 8).

### Not verified yet
- `make doctor` inside a Lima VM (Lima is not installed on the dev machine).
