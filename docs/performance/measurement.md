# Measurement honesty (brief 6.4)

## What is measured, and how
- **CPU time**: `cpu.stat` `usage_usec` of the run's own cgroup. It counts user and system time of every thread and
  child, so the program cannot hide work in a thread. The runner polls every 5 ms and kills at the limit. A program
  that exits between two polls with more CPU than the limit is still TLE (`verdict::from_run`).
- **Wall time**: `CLOCK_MONOTONIC`, from releasing the sandbox to the end of its init process. It includes process
  start and dynamic linking, a few milliseconds.
- **Memory**: `memory.peak` of the run's cgroup (anonymous memory, page cache of `/work` and `/tmp` tmpfs, kernel
  memory charged to it). MLE comes from `memory.events` `oom_kill`, never from comparing the peak to the limit.
- **One run, one core**: each slot owns one logical CPU (`cpuset.cpus`) and `cpu.max "100000 100000"` caps the run
  at one CPU's worth of time. At most `len(cpus)` runs execute at once (one lock file per slot).

## `judge calibrate`
Compiles a fixed integer-only reference (xorshift; no allocation, no memory traffic beyond L1), sizes it to about
`--target-ms` of CPU, then runs it `--runs` times one after another on the runner's slots. It prints min, median,
p95, max, standard deviation and coefficient of variation for CPU and wall time, with the machine description. Raw
samples go to `--csv` or `--json`.

## Results

| Date | Machine | Runs × target | CPU ms: min / median / p95 / max | CV | Wall ms: median / max | Data |
|---|---|---|---|---|---|---|
| 2026-12-24 | Docker Desktop VM on Apple silicon (aarch64, 10 vCPU, kernel 7.0.14-linuxkit; `apple,virtualization-generic-platform`), development laptop, other work running | 30 × 500 ms | 485.4 / 486.2 / 505.5 / 608.6 | 4.6 % | 489.0 / 611.0 | [json](../../bench/calibration/2026-12-24-docker-desktop-arm64.json), [csv](../../bench/calibration/2026-12-24-docker-desktop-arm64.csv) |
| 2026-12-24 | same, an earlier series a few minutes before (summary only, raw data not kept) | 30 × 500 ms | 487.3 / 487.9 / 488.6 / 488.9 | 0.08 % | 492.4 / 495.0 | — |
| 2026-12-24 | GitHub `ubuntu-24.04` hosted runner: AMD EPYC 9V74, 4 vCPU, SMT on, Azure VM, kernel 7.0.0-1020-azure | 20 × 500 ms | 458.6 / 459.0 / 465.1 / 481.9 | 1.14 % | 460.2 / 488.8 | CI run 51633601253, job `judge`, step "Calibration" (log only; GitHub keeps logs for a limited time) |
| — | production judge VM, x86_64 | | **not measured** (phase 8/10) | | | |

Reading: the shared x86_64 CI VM (SMT on, other tenants) had a max 5 % above the median. On the arm64 laptop, at a quiet moment the spread was under 0.1 %. In the saved series, one run in 30 took 25 % longer (608.6 ms
against a median of 486.2 ms), and so did the wall time: the virtual CPU was descheduled or slowed by the host. It
happened on a laptop with other work running. CPU time inside a VM does not separate "the guest used the CPU" from
"the host stole it". This is exactly the noise the near-limit rerun rule absorbs. **arm64 timings are not comparable
with x86_64 production**, so time limits are not calibrated from these numbers.

## What distorts the numbers
- **SMT (hyper-threading)**: two logical CPUs of one core share execution units and caches. A run on one sibling
  slows when the other sibling is busy, by an amount that depends on the neighbour's work (not measured here).
  Rule: in `cpus` use one logical CPU per physical core and leave its sibling idle (`lscpu -e`: same `CORE`), or
  turn SMT off (`/sys/devices/system/cpu/smt/control`). `judge calibrate` prints the SMT state.
- **Turbo and frequency scaling**: a run can finish faster on a cold, boosting core than after minutes of load,
  and slower on a hot package. On a VM we cannot control it. On our own hardware: `performance` governor, turbo off
  (`intel_pstate/no_turbo` or `cpufreq/boost`). `judge calibrate` prints the governor.
- **Virtualisation**: steal time (the host runs another guest on our physical CPU) is charged as CPU time
  of whatever the guest was running. Noisy neighbours on cloud VMs make the tail worse. Dedicated-core instance
  types reduce it. The near-limit rerun rule and limits set with margin (2–3× the reference solution, brief 13) absorb it.
- **Caches and memory bandwidth**: slots on one socket share L3 and memory bandwidth. A memory-heavy neighbour can
  slow a memory-heavy solution. The hostile suite checks that an ordinary neighbour stays correct and fast, but
  interference between two memory-heavy runs is **not measured**.
- **Start-up cost**: wall time includes a few milliseconds of namespace setup and `execve`. CPU time includes the
  dynamic loader (about 1–3 ms for a C++ binary in the 2026-12-24 runs; Python start-up is about 8–10 ms CPU).
