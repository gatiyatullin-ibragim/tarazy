# Progress

## Current phase: 1 (design directions)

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

### Next: phase 2 (skeleton)
- Compose stack, CI, sign-up/login/2FA, roles, design tokens of direction A, contract fixtures.

### Open questions
- Whether a rented x86_64 VM will be available for phase 8 measurements (asked in phase 8).

### Not verified yet
- `make doctor` inside a Lima VM (Lima is not installed on the dev machine).
- Sandbox prerequisites on the GitHub `ubuntu-24.04` runner (phase 3).
