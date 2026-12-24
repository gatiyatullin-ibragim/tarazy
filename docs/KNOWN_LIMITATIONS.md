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
- **No coverage report yet:** `pcov` is not built into the PHP 8.6 image. Critical-path tests exist; the report
  arrives in phase 4 together with the submission path.
- **No axe / Playwright checks in CI yet.** The phase 2 pages were checked by hand with Playwright 1.66.1 in Docker
  (light, dark, 390 px; no console errors besides the expected COOP warning on plain HTTP). Automated E2E and axe
  arrive in phase 4.
- **Mobile admin table** scrolls horizontally instead of reflowing into cards.
- **Passkeys** (Fortify 1.45 feature) are switched off: not in the brief's scope; noted in ROADMAP.
- **Login limit counts successful attempts too:** 5 per minute per account and IP, 30 per minute per IP. A shared
  classroom NAT could reach the per-IP limit during a mass sign-in at contest start; to be measured in phase 8.
- **CI builds the PHP image without a layer cache:** the build step took 2 min 4 s in CI run 51615504624; the whole PHP job took 2 min 13 s in run 51617624953 (issue #9).
- **Garage** starts in Compose but has no layout, bucket or keys until phase 5 (`make garage-init`).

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

## Residual risks by design
- Sandbox isolation shares the host kernel (ADR-0003, threat model residual risk 1).
- A compromised judge host can report false verdicts for jobs it receives (threat model residual risk 2).
