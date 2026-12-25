# Progress

## Current phase: 6 (contests) done; next is phase 7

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

### Phase 4 (2026-12-25): end-to-end path
- Submit in the browser → transaction (submission + attempt #1 + outbox) → `tarazy:outbox-relay` → `jobs.practice` →
  `judge-worker` (Rust, new crate, unprivileged, no DB credentials) → `sandbox-runner` → `results` →
  `tarazy:results` (schema check, fencing, at-most-once apply) → Reverb → verdict on the page.
- Problems module (minimal, phase 5 extends it): three original demo problems with generated tests in Garage,
  content-addressed `tests/<sha256>`; reference solutions get OK through the real judge.
- **Acceptance met: `kill -9` does not lose a submission.** `scripts/chaos/kill.sh` submits 6 slow solutions and
  sends SIGKILL mid-run; checked for `judge-worker`, `sandbox-runner`, `result-consumer` and `outbox-relay`:
  6/6 OK every time, exactly one attempt and 10 test rows each, reconciliation all zeros. For the worker kill, the
  2 jobs in progress were redelivered and judged again (`deliveries: 2` in the log).
- Found by tests and fixed: the status trigger referenced `NEW.current_attempt_no` on the attempts table (plpgsql does
  not short-circuit `AND`); `currentAttempt` built invalid SQL; a verdict published before the browser subscribed was
  only picked up by the 5 s poll (now re-read after subscribing); two fields labelled «Язык» on one page; Caddy kept a
  stale Caddyfile after edits (needs `--force-recreate`, like Garage); the judge dev image target.
- Tests: 197 Pest (property test: 30 random interleavings of progress, results, redeliveries and rejudges against a
  sequential model; all 25 status pairs against trigger and enum), 37 Rust, hostile suite still 19/19 after the
  pipeline refactor, 7 Playwright tests with axe WCAG 2.2 AA (sign-up, mail verification via Mailpit, TOTP 2FA, sign-in,
  catalogue, OK and WA verdicts by push). PHP line coverage 88.6 % (Xdebug, `make coverage`).
- Observed in the browser suite on the arm64 dev machine (single runs, not a benchmark): verdict visible 0.4–1.2 s
  after clicking «Отправить» for A+B. Not measured under load.
- CI: new job `e2e` (`make up`, `make seed`, chaos for four services, browser suite) behind `ci-gate`; the PHP job now
  runs Pest with coverage and publishes the report (issues #5, #6).

### Phase 5 (2026-12-25): problems
- **Acceptance met: a problem is created and published without the console.** The browser test `author.spec.ts`
  signs in as the demo teacher, creates a problem, writes the statement with formulas (live preview), adds a
  validator, three tests and two author solutions (OK, WA), runs the package check on the real judges, publishes,
  and finds the problem in the catalogue with its formulas rendered as MathML. axe finds no violations on every page.
- Versions (ADR-0013): `problem_versions` with one draft per problem; triggers freeze published versions, their tests,
  subtasks and solutions; submissions record `problem_version_id` (composite FK). Data migrated from phase 4.
- Teacher checkers: manifest `checker-cpp20`, run by the unchanged runner as `./main input.txt output.txt answer.txt`
  (0 OK, 1/2 WA, else IE). Job kind `validate` for validators. Contract changes: `checker.language` +
  `checker.source_sha256` instead of `binary_sha256`; new schema `problem-package`.
- Package check: validator + every author solution as ordinary submissions; publication only with a passed check on
  the current fingerprint. Teacher pages: list, create, zip import, editor (statement, limits, checker, validator,
  tests, samples, subtasks, solutions, catalogue, check and publish). Every action audited.
- Statement: CommonMark with `html_input: escape`, math extension, symfony/html-sanitizer allow-list; Temml in the
  browser with inline styles stripped (CSP).
- Safe zip import: in-memory, strict names, no links or devices, entry/size/ratio caps, header sizes verified.
- Catalogue: search, topic, difficulty, solved/unsolved filters; solved status through `Problems\Contracts\SolvedStatus`
  implemented by Submissions (dependency inversion; the architecture test still passes).
- **12 original demo problems** on a scales theme, difficulty 1–5, every checker kind, subtasks in three, a custom
  checker in one; each with a strict validator, C++/Python author solutions and deliberately wrong/slow ones.
  `make demo-check`: all 12 passed on the arm64 dev machine, 40.6 s for all (one run, not a benchmark); also in CI.
- Found by tests and fixed: a corrupted deflate stream made `fread` warn, which became a 500 (fuzz test; now a clear
  refusal); `tests/1.in` next to `tests/01.in` silently dropped one file; `migrate:fresh` keeps functions, so trigger
  functions are `CREATE OR REPLACE`; the editor kept stale sample flags after a save (browser screenshot; components
  are now keyed by their data); a demo generator ran out of the 256 MiB test memory limit.
- Tests: 274 Pest (XSS vectors, archive attacks, two fuzz tests for archives and manifests, a markdown fuzz test,
  access rules, immutability in the database), 42 Rust (property tests for language manifests and job parsing),
  hostile suite 22/22 (custom checker cannot be spoofed; crashing, looping, forking, networked checkers give IE;
  validator mode), 12 Playwright tests.

### Phase 6 (2026-12-25): contests, scoreboard, freeze, rejudge
- **Acceptance met: the scoreboard property test and the contest E2E pass.** `ScoreboardPropertyTest` (16 seeds ×
  45 random events) compares incremental cells with a full recompute after every step; two deliberate bugs each made
  it fail. `contest.spec.ts` (8 steps, real judges, axe on every page): a teacher makes a group and an ICPC contest,
  three demo students take part, a question gets a public answer, the freeze hides a late solve from another student
  (page and API) but not from its author or the jury, a rejudge shows its preview and applies after confirmation,
  the contest ends, unfreezes and exports CSV. 46 s and 1.5 min in two runs on the dev machine, most of it waiting
  for the start.
- Modules: Groups (new), Contests (new), Scoreboard (new); Submissions and Problems extended. Edges stay inside the
  architecture test; Contests now also depends on Identity (`Directory`: verified accounts by e-mail, names).
- ADR-0014: cells keep per-submission facts, observers instead of direct calls, rejudge through shadow attempts,
  per-contest version in the cache key. ADR-0007 amended.
- ICPC and IOI (subtask points or share of passed tests), per-participant extra time, freeze now, end now, unfreeze
  after the end, announcements, questions to the jury, pinned problem versions, unlisted problems for contests,
  CSV with formula escaping, audit of every jury action, contest priority and `CONTEST_MAX_LAG`.
- Frontend: contest list, contest page with a server-time timer and own results, contest problem page (shared
  `ProblemView`), live scoreboard (Reverb event → API re-read, 30 s polling fallback), jury pages (settings,
  problems, participants, announcements, questions, all submissions, rejudge with preview), groups, listed toggle.
- Found by tests and fixed: two submissions in the same second were ordered by their random public ids, so an OK
  could count before the WA sent just before it (a flaky rejudge test; facts now carry the order of arrival, unit
  test with the expected penalty added). The property test could not see it: both sides shared the tie-break.
  Practice jobs were sent with `stop_on_first_failure = false` since phase 5, because the
  model did not know the database default of `kind` (regression test added); the rejudge lost the old results after
  applying (now kept in the batch); a stale `Cells` singleton held the previous broadcaster in tests; latent
  brass-coloured small text failed axe colour contrast (now only borders are brass, as the tokens say).
- Checks: 324 Pest tests, Larastan 9 with no errors, Pint, tsc, ESLint; 20 Playwright tests; `make chaos` (four
  services) and `make demo-check` (12/12) pass. Judge code not changed.

### Next: phase 7
- Similarity (Rust `similarity-worker`, no database access), administration, audit viewer; verified on synthetic
  plagiarism sets (PLAN.md §4).

### Open questions
- Whether a rented x86_64 VM will be available for phase 8 measurements (asked in phase 8).

### Not verified yet
- `make doctor` inside a Lima VM (Lima is not installed on the dev machine).
