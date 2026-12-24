# Progress

## Current phase: 0 (plan and architecture), waiting for the owner's review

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

### Next
- Owner answers decisions D1–D7 in `docs/PLAN.md` and approves (or corrects) the plan.
- Phase 1: three design directions for the submission page with screenshots, then stop.

### Open questions
- D1–D7 in `docs/PLAN.md` §5.
- Whether a rented x86_64 VM will be available for phase 8 measurements (asked in phase 8).

### Not verified yet
- `make doctor` inside a Lima VM (Lima is not installed on the dev machine).
- Sandbox prerequisites on the GitHub `ubuntu-24.04` runner (phase 3).
