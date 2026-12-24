# ADR-0003: Own sandbox instead of isolate, nsjail, gVisor or Firecracker

- Status: accepted (owner approved phase 0 on 2026-12-24); implemented in phase 3, hostile suite passing
- Date: 2026-12-24

## Context
Section 6 of the brief: every submission, its compilation and the teacher's checker are hostile. We need
namespaces, read-only root, tmpfs work dir, no network, allow-list seccomp per language and stage, cgroups v2
limits with exact CPU and memory accounting, whole-tree kill, and cleanup even after a worker crash.

## Options

| Option | What it gives | Price | Switch to it when |
|---|---|---|---|
| **isolate** (IOI judge sandbox) | Battle-tested in olympiads; cgroups v2 support; boxes as directories | No seccomp allow-list; C codebase driven by CLI flags; setuid binary; we would parse its meta files; limited control over per-stage policy | We lack capacity to maintain our own runner and accept a coarser syscall policy |
| **nsjail** | Namespaces, cgroups v2, seccomp via Kafel, mature (Google) | Large config surface; Kafel policy language; C++ build; resource numbers still have to be read from cgroups ourselves | Our runner has a security bug class nsjail already solves, or we need features like `MACVLAN` we will never build |
| **gVisor (runsc)** | A user-space kernel: hostile code no longer talks to the host kernel directly | Syscall overhead distorts timing (critical for TLE fairness); container runtime integration; harder `memory.peak` semantics | A kernel escape becomes a realistic threat for our deployment, and we accept re-calibrating time limits |
| **Firecracker microVMs** | Hardware virtualisation per run: separate kernel | ~100 ms+ boot per run unless snapshots are pooled; needs KVM (nested virtualisation on cloud VMs is often unavailable or slow); much more infrastructure | Running untrusted code for the public internet, or per-run kernel isolation becomes a requirement |
| **Own runner (chosen)** | Exactly the layers of section 6.1, structured output, per-language manifests, testable hostile suite | We own the security of the code; review burden; bugs here are security bugs | See below |

## Decision
Build `sandbox-runner` in Rust, keeping it small and auditable. Defence in depth, as layered in
[security/sandbox.md](../security/sandbox.md): user namespace mapped to a per-slot unprivileged host UID,
pid/mount/net/ipc/uts/cgroup namespaces, `pivot_root` into a read-only per-language rootfs, size-limited tmpfs,
`no_new_privs`, all capabilities dropped, seccomp allow-list per stage, cgroups v2 limits with `cgroup.kill`,
rlimits, a clean environment and closed descriptors. The hostile suite (brief 6.5) is the acceptance test.

**Residual risk, stated plainly:** all of this shares the host kernel. A kernel vulnerability reachable through
the allowed syscalls can break out. We reduce that by a short syscall allow-list, a dedicated judge VM with no
secrets except a judge-only Redis credential and read-only test access, and no outbound network except Redis,
object storage and telemetry. We do not eliminate it.

## Price
- Weeks of work in phase 3 that isolate would give in a day.
- Every runner bug is a security bug; we must keep the hostile suite running in CI.
- We must compare our profile against nsjail's defaults during review instead of inheriting its years of fixes.

## Revisit when
- Phase 3 cannot pass the full hostile suite within its time box: fall back to **nsjail** behind the same `RunSpec`
  interface (the runner is the only component that changes).
- The platform opens to anonymous internet users, or a kernel escape through our allow-list is published: move to
  **gVisor** or **Firecracker** and re-calibrate time limits.
