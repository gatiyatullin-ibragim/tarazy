# Plan

Status: phase 0, written 2026-12-24. The brief is [product/brief.md](product/brief.md); this file records how it is
read, where it is ambiguous, the main risks and the decisions that need the owner.

## 1. Ambiguities and contradictions in the brief

| # | Where | Issue | Proposed reading |
|---|---|---|---|
| A1 | 13.1 "Process" | Rules on `main` require CI checks, but no CI exists until phase 2. (First assumed that GitHub would not enforce rulesets on a private repo; a probe showed it does, `enforcement: active`.) | Ruleset `main-protection` is active since phase 0: no deletion, no force push, linear history, PR with squash only, 0 approvals. The required check `ci-gate` is added in phase 2 when its workflow exists. Only the very first commit went straight to `main`. |
| A2 | 6.5, 13.1 | Sandbox tests need user namespaces, cgroup delegation and root. Standard GitHub runners are VMs with passwordless `sudo`, but Ubuntu 24.04 restricts unprivileged user namespaces through AppArmor. | Phase 3 tries the full hostile suite on `ubuntu-24.04` with `sudo` and the sysctl relaxed. If it cannot run there, the README says so and shows where it runs; no self-hosted runner on the public repo. |
| A3 | 12.4 | "Load generator separate from the server" and judge throughput on 1/2/4/8 cores: the development machine is one Apple M1 Pro laptop (arm64). | Phase 8 needs an x86_64 machine for numbers that mean anything for production. Measurements on the laptop are labelled "single host, arm64, generator co-located". Renting a VM costs money, so it is asked for in phase 8. |
| A4 | 5.3 priorities | Where do custom runs ("run on my input") go: contest, practice or rejudge? | In the class of their context (contest or practice) with their own per-user rate limit. |
| A5 | 7, ICPC | Is a compilation error penalised in ICPC mode? | No by default (ICPC World Finals practice), per-contest switch `penalize_ce`. |
| A6 | 7, freeze | During a freeze, does a participant see their own verdicts? | Yes, their own; others' frozen cells show "pending". Freeze applies to ICPC; for IOI it hides other participants' scores. |
| A7 | 6, "user checkers" | Does "пользовательские чекеры" mean checkers written by teachers or by students? | Teacher-supplied checkers. Students cannot upload checkers; both are sandboxed anyway. |
| A8 | 5.1 | The language of `outbox-relay` is not stated. | A Laravel console process: it needs the database and nothing else, and the judge stays database-free. |
| A9 | 5.1 | Similarity worker data access is not stated. | Same rule as the judge: no database. Web exports the source set to storage, the worker returns results through a stream. |
| A10 | 13, 15 | Technical docs are in English; `INTERVIEW.md` is written for the owner. | Decision D6 below. |
| A11 | 7, e-mail | Verification and password reset need SMTP in production. | Mailpit in development. A production mail relay may cost money: asked in phase 10. |
| A12 | 3, "Redis Streams" | Redis 8 is AGPL-3.0 / RSALv2 / SSPL; Valkey is the BSD fork with the same Streams API. | Decision D3 below. |
| A13 | 3, storage | The usual choice, MinIO, has no maintained community edition any more. | Decision D4 below. |

## 2. Environment found

| Item | Value |
|---|---|
| Host | macOS 26.7.3, Apple M1 Pro, 10 cores, 32 GB |
| Docker | Docker Desktop 29.9.2, LinuxKit kernel 7.0.14, cgroups v2 |
| `make doctor` | passes inside a privileged Docker Desktop container (2 warnings: arm64, swap on the VM) |
| Missing locally | PHP, Composer, Rust: not needed on the host, every toolchain runs in containers |
| GitHub | `gh` 2.105.0, logged in as `gatiyatullin-ibragim`, scopes `repo, workflow, read:org, gist` |

The sandbox is developed in a Lima VM (Debian 13, `scripts/doctor/lima.yaml`) or a privileged container. Both are
arm64: right for security behaviour, wrong for timing numbers (A3).

## 3. Phases and exit criteria

| Phase | Output | Exit criterion (verifiable) |
|---|---|---|
| 0 | private repo, this plan, `make doctor`, diagrams, ADR drafts, threat model | owner approved |
| 1 | three design directions of the submission page as static prototypes with screenshots | owner chose one |
| 2 | Compose stack, CI, sign-up/login/2FA, roles, design tokens, contract schemas v1 | `git clone && make up` on a clean machine; CI green; question about going public asked |
| 3 | `sandbox-runner`, `judge` CLI, C++ and Python manifests, `judge calibrate` | every hostile test passes its three checks; no leftover processes, cgroups, files |
| 4 | submit → outbox → stream → judge → result → live verdict on screen | `kill -9` of a worker mid-test loses and duplicates nothing (scripted test) |
| 5 | problem editor, versions, checkers, package validation, import | a teacher creates and publishes a problem in the browser only (Playwright) |
| 6 | contests, ICPC/IOI scoreboards, freeze, rejudge with preview, CSV export | scoreboard property test and contest E2E pass |
| 7 | similarity, admin, audit | verified on synthetic plagiarism sets |
| 8 | observability, load, chaos, one real optimisation | report and charts generated from raw data by `make bench` |
| 9 | design polish, accessibility, documentation | checklist of brief §16 closed |
| 10 | two-VM deployment, pilot guide | trial contest done (purchases agreed with the owner) |

Each phase gets a GitHub milestone. Issues are created when the phase starts, not in advance.

## 4. Top three risks and how each is tested early

| Risk | Why it is top | How we find out early | Fallback |
|---|---|---|---|
| **R1. The sandbox is not as strong as it looks**, or its accounting is wrong (missed OOM, wrong TLE/SV attribution, leftovers after crashes) | It is the whole point of the product; a bug is a security bug; nothing above it matters if it fails | Phase 3 starts with the hostile suite written first (tests before runner). Each case checks verdict, leftovers (`/sys/fs/cgroup` subtree, processes by UID, tmpfs), and a neighbour run's verdict and time. A crash test kills the runner mid-run and asserts cleanup on restart. The RunSpec parser is fuzzed. Our seccomp list is diffed against nsjail's defaults. | Keep `RunSpec`, swap the runner internals for nsjail (ADR-0003). Phase 4 does not start until the suite passes. |
| **R2. Exactly-once effect breaks under real failures** (lost job between relay and stream, duplicate results applied, old attempt overwriting a rejudge) | Zero losses and zero duplicates is a success criterion; such bugs show up only under concurrency | The contract fixtures in phase 2 already include duplicate, out-of-order and stale-attempt messages. Phase 4 ends with a scripted `kill -9` test and the reconciliation query; phase 8 repeats all 12.3 scenarios under load. Consumer apply logic gets a property test (random interleavings of duplicates, rejudges and crashes vs. a sequential model). | The guarantees are in PostgreSQL constraints, so a bug shows as a rejected write and an alert, not as silent corruption. |
| **R3. Measurements are not honest** (timing noise makes TLE unfair; load numbers taken on one laptop with a co-located generator) | The brief forbids invented or misleading numbers; unfair TLE is the first thing students notice | `judge calibrate` is built in phase 3, not phase 8, and reports run-to-run spread on the dev VM. Every number records CPU, memory, kernel, commit, duration and command. A rented x86_64 VM for phase 8 is requested before measuring (A3). | Publish the spread and the limits of the setup instead of a target we did not meet. |

Secondary risks: PHP 8.6 is five weeks old (fallback 8.5, ADR-0011); the project is very large for one person (phases
are cut so each ends in something usable; anything cut goes to `KNOWN_LIMITATIONS.md`); arm64 development hides
x86_64-only issues in seccomp profiles (syscall tables differ per architecture; the CI runner is x86_64).

## 5. Decisions (answered by the owner on 2026-12-24: all recommendations accepted)

| # | Decision | Accepted choice | Why it was the owner's call |
|---|---|---|---|
| D1 | PHP 8.6 or 8.5 | 8.6.1, falling back to 8.5 only if an extension blocks it | runtime choice for the project's life |
| D2 | PostgreSQL 18.7 or 19.0 | 18.7 now, 19 after 19.2 | upgrade cost later vs newest features now |
| D3 | Redis 8 (AGPL tri-licence) or Valkey 9 (BSD-3) | Valkey 9.2: same Streams API, permissive licence, no code difference | licence choice |
| D4 | Object storage: Garage (AGPL, single binary) or SeaweedFS (Apache-2.0, more parts) | Garage | licence and operations trade-off |
| D5 | Project licence | Apache-2.0 (permissive, with patent grant); MIT if you prefer the shortest | irreversible once public |
| D6 | Language of `docs/INTERVIEW.md` | Russian: it is for you to prepare, not for the reader of the repo | your preparation |
| D7 | Commit e-mail | the repository uses your GitHub no-reply address, not your university address, so it does not appear in a public history | privacy; changing it after going public would mean rewriting history |
