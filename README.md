# Tarazy

An online judge for university programming courses and contests: students submit code, an isolated Rust sandbox
runs it against hidden tests, and the verdict arrives live.

> **Status: design phase.** Nothing runs yet except `make doctor`. Architecture, decisions and risks are written
> down before code: start with [the plan](docs/PLAN.md) and [the architecture overview](docs/architecture/overview.md).

## What is interesting here
- **Hostile code by default.** Submissions, their compilation and teachers' checkers run in a custom sandbox:
  namespaces, read-only root, seccomp allow-lists per language, cgroups v2 limits. The residual risk of a shared kernel
  is stated, not hidden ([ADR-0003](docs/adr/0003-own-sandbox.md), [threat model](docs/security/threat-model.md)).
- **No lost or duplicated submissions**, by design rather than by hope: transactional outbox, at-least-once delivery,
  idempotent results, fencing against stale attempts ([submission flow](docs/architecture/submission-flow.md)).
- **Numbers you can reproduce.** Every performance figure will link to raw data and the command that produced it.
  There are no figures yet, because nothing has been measured.

## Check your machine
```sh
make doctor
```
The sandbox needs Linux with cgroups v2. On macOS the check runs in a Lima VM or a privileged Docker container;
see [scripts/doctor/README.md](scripts/doctor/README.md).

## Documentation
| | |
|---|---|
| [docs/PLAN.md](docs/PLAN.md) | phases, risks, open decisions |
| [docs/architecture/](docs/architecture/) | C4 overview, submission flow, data model, failure modes |
| [docs/adr/](docs/adr/) | architecture decision records |
| [docs/security/threat-model.md](docs/security/threat-model.md) | STRIDE threat model and residual risks |
| [contracts/](contracts/) | JSON Schemas for PHP↔Rust messages |

## Licence
[Apache-2.0](LICENSE).
