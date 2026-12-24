# Progress

## Current phase: 3 (sandbox and judge CLI), next to start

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

### Next: phase 3
- Sandbox runner and judge CLI (brief §6, §14), starting with the risks R1–R3 checks from PLAN.md.

### Open questions
- Whether a rented x86_64 VM will be available for phase 8 measurements (asked in phase 8).

### Not verified yet
- `make doctor` inside a Lima VM (Lima is not installed on the dev machine).
- Sandbox prerequisites on the GitHub `ubuntu-24.04` runner (phase 3).
