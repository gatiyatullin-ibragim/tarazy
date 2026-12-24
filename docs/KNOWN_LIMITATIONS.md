# Known limitations

Updated at the end of every phase. Each entry: what is missing or weak, the effect, and where it is tracked.

## Phase 0
- Nothing is implemented beyond `make doctor`; all architecture documents are drafts marked as such.
- `make doctor` has been run on Docker Desktop (arm64, kernel 7.0.14) only. Not yet run in a Lima VM, on native
  x86_64 Linux, on WSL2, or on the GitHub runner.
- Branch protection on `main` cannot be enforced while the repository is private on GitHub Free (PLAN.md A1).

## Residual risks by design
- Sandbox isolation shares the host kernel (ADR-0003, threat model residual risk 1).
- A compromised judge host can report false verdicts for jobs it receives (threat model residual risk 2).
