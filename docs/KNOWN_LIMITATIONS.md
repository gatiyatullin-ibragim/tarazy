# Known limitations

Updated at the end of every phase. Each entry: what is missing or weak, the effect, and where it is tracked.

## Phase 0
- Nothing is implemented beyond `make doctor`; all architecture documents are drafts marked as such.
- `make doctor` has been run on Docker Desktop (arm64, kernel 7.0.14) only. Not yet run in a Lima VM, on native
  x86_64 Linux, on WSL2, or on the GitHub runner.
- ~~The `main` ruleset does not yet require a CI check~~: resolved in phase 2, `ci-gate` is required.

## Phase 2
- **Kazakh interface:** the `kk` locale is wired (switcher, validation, fallback) but its strings are not translated;
  every key falls back to English. Needs a native speaker; tracked for phase 9.
- **Russian validation messages** cover the rules the app uses now; other Laravel rules fall back to English.
- ~~No coverage report~~ and ~~no axe / Playwright in CI~~: resolved in phase 4 (see below).
- **Mobile admin table** scrolls horizontally instead of reflowing into cards.
- **Passkeys** (Fortify 1.45 feature) are switched off: not in the brief's scope; noted in ROADMAP.
- **Login limit counts successful attempts too:** 5 per minute per account and IP, 30 per minute per IP. A shared
  classroom NAT could reach the per-IP limit during a mass sign-in at contest start; to be measured in phase 8.
- **CI builds the PHP image without a layer cache:** the build step took 2 min 4 s in CI run 51615504624; the whole PHP job took 2 min 13 s in run 51617624953 (issue #9).
- ~~Garage has no layout, bucket or keys~~: `scripts/dev/garage-init.sh` runs in `make up` since phase 4.

## Phase 3
- **x86_64 seccomp lists are checked only by CI.** The lists come from aarch64 `strace` plus the x86_64 legacy
  variants. The hostile suite passes on the GitHub x86_64 runner (19/19; its first run found a missing `getpgrp`),
  but there is no local x86_64 machine, and production-like hardware is not measured.
- **No coverage-guided fuzzing.** `RunSpec` parsing and validation are covered by proptest properties (random
  input never panics; accepted specs satisfy every bound), not by `cargo fuzz` (it needs a nightly toolchain).
- **The seccomp lists have not been diffed against nsjail's or Docker's default profile** call by call. The risk:
  an allowed call with a known kernel bug. Planned review before the first release.
- **Fallback tunnel devices inside a container.** In the development and CI container the runner cannot set
  `net.core.fb_tunnels_only_for_init_net=2` (it exists only in the initial network namespace), so sandboxes there see
  down `tunl0`, `gre0`, … next to `lo`. They cannot be brought up (no `CAP_NET_ADMIN`, `socket` is SV). On the judge
  VM the runner sets the sysctl itself.
- **Checkers are built in only** (`exact`, `tokens`, `float:<eps>`). Teacher-written checkers arrive in phase 5; they
  will run in the sandbox with their own profile, because the brief treats them as hostile too.
- **Interactive problems are not supported** (one stdin file, one stdout file per run).
- **Calibration exists for the arm64 development VM and one GitHub x86_64 runner only** (shared VMs, both noisy).
  The production VM is not measured (phase 8/10). SMT and memory-bandwidth interference are not measured.
- **Languages:** C++20 (GCC 14.2) and Python 3.13 only, from Debian trixie packages. More languages are a manifest
  plus seccomp profile each; not in scope now.
- **The runner reaps finished handlers only when a new connection arrives**, so a finished handler stays a zombie
  until then (bounded by `max_pending`). Harmless, but visible in `ps`.

## Phase 4
- **The judge runs in the development Compose stack next to PostgreSQL.** This is for development and CI only; the
  brief forbids it in production. The two-VM deployment (worker with only a Redis key and the read-only S3 key) is
  phase 10.
- **The web image does not contain `contracts/`;** Compose mounts it at `/contracts`. The production image must copy
  it (phase 10), otherwise `tarazy:results` refuses to start.
- **No rejudge yet.** The `jobs.rejudge` stream, attempt numbers, fencing and the trigger rule "back to `queued` only
  with a new attempt" exist and are tested, but nothing produces rejudges until phase 5/6.
- **Contest priority is not exercised:** all submissions are practice until contests exist (phase 6), and
  `CONTEST_MAX_LAG` is not implemented.
- **Queue position** counts queued submissions with a smaller id; it ignores priority classes and jobs already running.
- **Dead letters raise no alert yet:** they are logged and the attempt becomes `IE`; alerting is phase 8.
- **One result-consumer.** Results are a consumer group and could be shared, but every consumer reads the whole
  `progress` stream, so two consumers would broadcast each progress event twice. Fine for one web VM.
- **Timeouts are not measured under load:** heartbeat every 5 s, reclaim after 30 s idle, dead letter after 3
  deliveries are design values; phase 8 measures them.
- **Browser tests use Chromium only,** one viewport (1280 px) and the Russian interface. 390 px and dark theme are still
  checked by hand.
- **Coverage uses Xdebug 3.6.0alpha1** in a separate image stage (ADR-0011 exception), because no stable coverage
  driver builds on PHP 8.6 yet. Measured on 2026-12-25: 88.6 % of PHP statements (`make coverage`); the critical
  paths are listed in the CI job summary. Rust has no coverage report.
- **Process supervision in development** is Compose `restart: unless-stopped`; systemd units arrive with deployment.

## Phase 5
- **Package checks share the practice queue** (and its capacity limit) with students. A teacher's check of a problem
  with slow expected-TLE solutions occupies a judge slot for every test of every such solution: the twelve demo
  packages took 40.6 s on the arm64 development machine with one worker (one run, not a benchmark).
- **The checker is recompiled for every judged submission.** No cache of compiled checkers yet (ADR-0013).
- **Only C++20 checkers;** validators and author solutions may use any supported language. Interactive problems are
  out of scope (brief §4).
- **Subtask scores are computed only in IOI contests** (since phase 6). Practice shows the verdict of the whole
  problem and stops at the first failed test.
- **Package-check items are visible only to the teacher who started the check;** an administrator or a co-author
  cannot open them yet (there are no co-authors: a problem has one author, administrators manage every problem).
- **A teacher cannot download hidden tests back from the editor;** the editor shows sizes and hashes. Keep the source
  package.
- **Expand–migrate–contract in one migration.** `2026_12_26_100000_create_problem_versions` moves columns from
  `problems` to versions in one step and is not reversible (`down()` refuses). Acceptable because nothing is
  deployed; from the first release on these are separate migrations.
- **Demo problems are published without a check by `make seed`** (audited as `checked: false`); `make demo-check`
  and the CI `e2e` job run the real check.
- **Timings in the demo packages' limits** were chosen on the arm64 dev machine; expected-TLE solutions are far
  (orders of magnitude) beyond the limits, but the limits are not calibrated for x86_64 production (phase 8/10).
- **Temml renders MathML;** browsers without MathML Core show the formulas as plain TeX-like text. Not checked in
  Safari or Firefox (browser tests use Chromium only).
- **Catalogue search is `ILIKE` over titles and slugs** with no index, limited to 1000 rows; enough for a university
  catalogue, not measured beyond the demo set.

## Phase 6
- **A group is copied into a contest when it is added.** Later changes to the group do not reach the contest; add the
  group again (already present participants are skipped) or add people by e-mail.
- **One jury per contest: its owner and the administrators.** No co-jurors, no separate "observer" role.
- **The scoreboard API is session-only.** `/api/v1/contests/{id}/scoreboard` needs a signed-in browser session; API
  tokens and the OpenAPI description are not done yet.
- **A repin stays if the rejudge is cancelled.** Taking a newer problem version is applied when the rejudge starts
  (the page warns about it); cancelling the rejudge does not move the contest back to the old version.
- **Submissions that arrive while a rejudge runs** are judged on the current pinned version and are not part of the
  batch; the preview covers only the submissions that were final when it started.
- **Rejudge exists for contests only.** Practice submissions are not rejudged.
- **A participant's own row updates by polling** (every 30 s on the contest page and the scoreboard) or by the
  public event when the public board changes; it has no channel of its own.
- **Unfreeze waits for the largest extra time.** With one participant on +60 minutes, the board stays frozen for
  everyone until that participant has finished too.
- **ADR-0007's 250 ms coalescing window is not implemented:** each change bumps the version and the next read rebuilds
  the board. Not measured under load (phase 8).
- **The contest lists show the phase without extra time.** `ContestController::phase()` uses the contest's own end;
  a participant with extra minutes sees "finished" in the list while the contest page (which includes the extra time)
  still lets them submit.
- **Times are entered in the profile's time zone** (Asia/Almaty by default) with the browser's date input; the input's
  display format follows the browser, not the interface language.
- **The scoreboard property test does not generate unfreeze or extra-time events.** It covers submissions, results
  in any order, duplicates, rejudges, freeze and extending the end; unfreeze and extra time are covered by feature
  tests (`FreezeTest`, `ContestsTest`), and every contest change recomputes the board. It compares two
  implementations with each other, so a rule error shared by both passes it; the rules themselves are checked by
  unit tests with expected values (`ContestRulesTest`).
- **Visual snapshots are screenshots, not pixel comparisons.** `contest.spec.ts` saves the key screens to
  `e2e/results/screens/`; nothing fails on a visual change.

## Residual risks by design
- Sandbox isolation shares the host kernel (ADR-0003, threat model residual risk 1).
- A compromised judge host can report false verdicts for jobs it receives (threat model residual risk 2).
