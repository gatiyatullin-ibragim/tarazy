# Tarazy

An online judge for university programming courses and contests: students submit code, an isolated Rust sandbox
runs it against hidden tests, and the verdict arrives live.

> **Status: phase 6 of 10.** Students pick one of twelve original problems (search, topics, difficulty, solved
> status), submit C++ or Python and watch the verdict arrive live. Teachers write problems in the browser, with
> formulas, tests, subtasks, their own checkers and author solutions, and publish only after a package check on the
> real judges. They run ICPC and IOI contests with a live scoreboard whose freeze never leaks, and rejudge with a
> preview of whose verdicts and places change. `kill -9` of any pipeline service loses nothing (checked in CI). Start with [the plan](docs/PLAN.md) and
> [the architecture overview](docs/architecture/overview.md). Русская версия: [README.ru.md](README.ru.md).

## What is interesting here
- **Hostile code by default.** Submissions, their compilation and teachers' checkers run in a custom sandbox:
  namespaces, read-only root, seccomp allow-lists per language, cgroups v2 limits. The residual risk of a shared kernel
  is stated, not hidden ([ADR-0003](docs/adr/0003-own-sandbox.md), [threat model](docs/security/threat-model.md)).
- **No lost or duplicated submissions**, by design rather than by hope: transactional outbox, at-least-once delivery,
  idempotent results, fencing against stale attempts ([submission flow](docs/architecture/submission-flow.md)).
- **Numbers you can reproduce.** Every performance figure links to raw data and the command that produced it.
  Load has not been measured yet (phase 8).

## Run it
Requirements: Docker with Compose v2, GNU make, bash, openssl. Nothing else on the host.
```sh
git clone https://github.com/gatiyatullin-ibragim/tarazy && cd tarazy
make up      # generates .env with random secrets, builds, migrates: http://localhost:8080, mail at :8025
make seed    # optional fictional demo accounts (demo-*@example.test), password = DEMO_PASSWORD in .env
make test    # Pest: unit, contract, architecture, feature (real PostgreSQL); frontend type check and build
make e2e     # browser tests with axe; needs `make up` and `make seed`
make chaos   # SIGKILL worker, runner, consumer and relay mid-run; every submission still judged exactly once
make demo-check  # package check of the twelve demo problems on the running judges
```
`make up` starts the judge (`sandbox-runner` in a privileged container, `judge-worker` unprivileged) next to the web
app for development only; production keeps them on a separate machine without database access.
The first administrator is made from the console: `docker compose run --rm web php artisan tarazy:role you@example.test admin`.

## Check your machine for the sandbox
```sh
make doctor          # kernel, cgroups v2, namespaces, seccomp
make judge-hostile   # brief 6.5 hostile suite against a real sandbox-runner (privileged container)
make judge-calibrate # timing spread of a reference program on this machine
make judge-shell     # shell with sandbox-runner running; try: judge run --lang cpp20-gcc --source a.cpp --tests DIR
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
| [docs/security/sandbox.md](docs/security/sandbox.md) | sandbox layers, seccomp policy, verdict priority, hostile suite |
| [docs/performance/measurement.md](docs/performance/measurement.md) | how time and memory are measured, calibration data, SMT/turbo/VM effects |
| [docs/product/problem-format.md](docs/product/problem-format.md) | how to write a problem: statement, checkers, validator, package format |
| [contracts/](contracts/) | JSON Schemas for PHP↔Rust messages and the problem package, with fixtures both sides test against |
| [docs/KNOWN_LIMITATIONS.md](docs/KNOWN_LIMITATIONS.md) | what is missing or weak, stated plainly |
| [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) | how to work on it, how to report a vulnerability |

## Licence
[Apache-2.0](LICENSE).
