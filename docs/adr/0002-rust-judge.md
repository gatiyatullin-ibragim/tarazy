# ADR-0002: Separate judge in Rust

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
The judge runs hostile code. It must create namespaces, cgroups and seccomp filters, read `cpu.stat` and
`memory.peak` precisely, kill whole process trees, and keep its own latency predictable while children misbehave.
It must not hold database credentials (brief, section 6.2).

## Options
1. **PHP workers calling a sandbox CLI.** One language; process control from PHP is coarse, every run forks a
   shell, and the worker would sit on the web VM with the database password.
2. **Go.** Good process control; the runtime starts threads before `main`, which complicates `unshare`/`setns`
   on Linux (namespaces are per thread); forking from a multithreaded Go process is restricted.
3. **C or C++.** Full control; memory-unsafe parsing of untrusted inputs in a privileged process.
4. **Rust.** Direct syscalls (`clone3`, `pivot_root`, `seccomp`) with no runtime threads in the runner, memory
   safety in parsers, Tokio for the I/O-bound worker.

## Decision
Rust. Two binaries: `judge-worker` (Tokio, unprivileged, Redis and S3 clients, Axum for `/health` and `/metrics`)
and `sandbox-runner` (synchronous, single-threaded before `clone3`, the only privileged process). All `unsafe` lives in
`judge/crates/sys/` with a `// SAFETY:` comment on each block.

## Price
- Two languages in one project; a contract (JSON Schema, `contracts/v1`) and contract tests on both sides are mandatory.
- Rust compile times slow CI; mitigated by `sccache`/`Swatinem/rust-cache`.
- Fewer people can review the judge than the PHP side.

## Revisit when
The kernel interfaces we rely on are wrapped by a maintained, audited sandbox that we can call instead (see
ADR-0003), and the Rust code shrinks to a queue client that PHP could replace.
