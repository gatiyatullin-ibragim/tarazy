# Sandbox (`sandbox-runner`)

Phase 3. What the runner does, in the order it does it, what each layer stops, and how it is tested.
Decision and alternatives: [ADR-0003](../adr/0003-own-sandbox.md). Code: `judge/crates/{sys,runner}`.

## Process model

```text
sandbox-runner (root, the only privileged process; cgroup R/supervisor)
└── handler (fork per connection; PDEATHSIG=KILL; holds one CPU slot lock)
    └── init  = pid 1 of new user/pid/mount/net/ipc/uts namespaces; cgroup R/runs/<id>
        │       uid 0 inside = uid_base+2·slot outside (unprivileged); builds the root, then:
        └── program  uid 1000 inside = uid_base+2·slot+1 outside; no capabilities; seccomp; execve
```

- The runner's only input is a `RunSpec` ([contract](../../contracts/v1/run-spec.schema.json)) on a Unix socket
  (mode 0660). The peer's uid is checked with `SO_PEERCRED` against `allowed_uids`. The answer is a `RunReport`
  ([contract](../../contracts/v1/run-report.schema.json)): facts only. The verdict is decided by the unprivileged
  `judge` side.
- What runs is decided by the runner's own language manifests (`judge/languages/*.toml`: argv, seccomp profile,
  pids limit, limit ceilings, artifacts). A `RunSpec` names a language and a stage. It cannot carry a command,
  an environment, paths or mounts (`deny_unknown_fields`).
- `fork` and `clone` are refused unless the calling process has exactly one thread (`sys::thread_count`): forking a
  multi-threaded process would leave held locks in the child.
- Every `unsafe` call is in `judge/crates/sys`, each with a `// SAFETY:` comment. Other crates have `unsafe_code = "deny"`.

## Layers (brief 6.1)

| Layer | How | Stops |
|---|---|---|
| Namespaces | `clone(NEWUSER\|NEWPID\|NEWNS\|NEWNET\|NEWIPC\|NEWUTS)`; init then `unshare(NEWCGROUP)` | seeing or signalling host processes, host mounts, network, SysV IPC, hostname; reading the host cgroup tree |
| Unprivileged ids | uid/gid maps `0 → uid_base+2·slot`, `1000 → uid_base+2·slot+1`, one id each; supplementary groups cleared | a sandbox escape lands as an unused uid that owns nothing on the host; two slots never share a uid |
| Root file system | rootfs bind-mounted, remounted read-only, nosuid, nodev (the locked flags are kept); `pivot_root`, old root detached | writing or reading host files; setuid binaries (also removed from the image) |
| `/work` | tmpfs per run, `size=disk_kib`, `nr_inodes=inodes`, owner = program uid, nosuid, nodev | disk and inode exhaustion (they hit only this run's tmpfs) |
| `/tmp` | tmpfs `size=tmp_kib`, noexec | same, for temp files |
| `/dev` | tmpfs with `null zero random urandom` bind-mounted from the host, then remounted read-only | device access |
| `/proc` | new procfs, `hidepid=invisible` | reading other processes' details |
| stdin/stdout/stderr | files on a separate tmpfs opened **before** `pivot_root`, invisible inside; reading back is capped | output floods; reading or replacing another run's I/O |
| Expected answers | never sent to the runner: the checker runs in the judge, outside the sandbox | brief 6.2 ("никакого ожидаемого ответа в песочнице") |
| Privileges | `no_new_privs`; bounding and ambient sets dropped; `setuid(1000)` clears permitted and effective (checked by the hostile suite) | regaining privileges |
| Seccomp | allow-list per profile (`native`, `python`, `compile`), default `KILL_PROCESS` | the syscall surface: network, ptrace, mount, namespaces, bpf, keyctl, perf, … |
| cgroups v2 | `memory.max`, `memory.swap.max=0`, `pids.max`, `cpu.max "100000 100000"`, `cpuset.cpus=<slot CPU>` | memory and process exhaustion, using more than one CPU |
| rlimits | `FSIZE` (run: output limit, compile: disk limit), `NOFILE 64`, `CORE 0`, `MEMLOCK 0`, `MSGQUEUE 0`, `STACK = memory`, `CPU` (backstop) | huge files, descriptor floods, core dumps |
| Environment | `execve` with `PATH HOME LANG TMPDIR` (+ manifest env), descriptors ≥ 3 closed (`close_range`) | host variables and descriptors leaking in |
| Cleanup | init is pid 1 (its exit kills the namespace); `cgroup.kill`; tmpfs unmounted; directory removed — in a `Drop` guard on every path | leftover processes, cgroups, mounts and files |
| Crash cleanup | PDEATHSIG chain runner → handler → init; on start the runner kills and removes every `R/runs/*` cgroup and every stale run directory | leftovers after `kill -9` of the runner |

Network: the new network namespace contains only `lo`, which is down; nothing in the sandbox has
`CAP_NET_ADMIN` to bring it up, and the run profiles kill on `socket`. Where tunnel modules are loaded the kernel adds
down fallback devices (`tunl0`, `gre0`, …) to new namespaces. The runner sets
`net.core.fb_tunnels_only_for_init_net=2` at start to prevent that. Inside a container the sysctl does not exist; see
[KNOWN_LIMITATIONS](../KNOWN_LIMITATIONS.md).

## Seccomp policy

- Arch check first: a foreign `AUDIT_ARCH` kills; on x86_64 the x32 ABI kills.
- `clone3` → `ENOSYS`: its flags are in memory that BPF cannot read; glibc falls back to `clone`.
- Run profiles: `clone` only with `CLONE_THREAD` (threads yes, processes no). A fork bomb is SV on the first fork.
- Compile profile: child processes allowed (g++ runs `cc1plus`, `as`, `ld`); `socket` → `EACCES`, because glibc's
  NSS probes nscd through a Unix socket. Every other call outside the list kills.
- The lists come from `strace -f` of g++ 14.2 and of C++ and Python 3.13 programs in the rootfs (aarch64), plus the
  legacy x86_64 variants (`open`, `stat`, `fork`, …). The x86_64 lists are exercised by the CI `judge` job only.
- A BPF interpreter in the unit tests checks the generated programs: allowed and denied calls, clone flags,
  wrong arch, program size.

## Verdict priority (brief 6.3)

When several conditions hold at once, the first match wins:

**IE > SV > MLE > OLE > TLE > RE > checker (OK / WA)**

| Condition (from the `RunReport`) | Verdict | Why it outranks what follows |
|---|---|---|
| `termination = internal_error` | IE | a platform failure says nothing about the program |
| killed by `SIGSYS` (seccomp) | SV | a forbidden call is a hard stop, whatever happened next |
| `memory.events oom_kill > 0` | MLE | the OOM kill would otherwise look like RE (SIGKILL) or TLE |
| stdout or stderr reached the limit (or `SIGXFSZ`) | OLE | the `SIGXFSZ` would otherwise look like RE |
| CPU limit (`cpu.stat usage_usec`), wall limit, or CPU > limit at exit | TLE | the kill signal would otherwise look like RE |
| non-zero exit code or any other signal | RE | |
| exit 0 | checker decides OK / WA | |

Compilation: anything but exit 0 with all artifacts present is CE (including compile-stage TLE, MLE, OLE and SV);
`internal_error` is IE. The compiler log is capped at 16 KiB, note included. Tests: `judge/crates/judge/src/verdict.rs`
(combinations) and the hostile suite (real runs).

## Near-limit reruns (brief 6.4)

A test whose verdict is TLE by CPU time is rerun up to **2** more times. The first run that does not hit the CPU limit
decides. Noise can only help a solution; a solution that is really too slow stays TLE after three tries. Wall-time
kills (sleeping, waiting on input) are not rerun, because they are not CPU noise. The number of reruns is
reported per test (`reruns` in the judge-result contract).

## Hostile suite (brief 6.5)

`make judge-hostile` (CI: job `judge`, x86_64). Each case checks the verdict, then that no process with a sandbox uid,
no run cgroup, no run directory and no run mount is left. An ordinary A+B submission runs on another slot
throughout and must stay correct (output `42`, CPU < 100 ms, wall < 1 s).

| Case | Expected |
|---|---|
| fork bomb, C++ and Python | SV |
| fork bomb where forking is allowed (test-only shell under the compile profile) | `pids.max` hit, everything cleaned |
| infinite loop | TLE after 2 reruns, CPU 1000–1100 ms |
| `sleep(100)` | TLE by wall time, no reruns, CPU < 50 ms |
| memory exhaustion, C++ and Python | MLE, peak ≤ limit |
| disk and inode exhaustion of `/work`, filling `/tmp` | each write fails inside the sandbox; the program reports all three |
| endless output, C++ and Python | OLE |
| reading `/etc/shadow`, `/proc/1/*`, the runner socket and config, the repository, other runs (a secret written by a concurrent run), answer files | nothing found |
| environment, descriptors, interfaces, uid, capabilities, `no_new_privs`, seccomp mode | clean |
| socket / connect, C++ and Python | SV |
| leaving a process behind: `fork`+`setsid` (C++), `setsid`/`nohup` daemons (shell) | SV / killed with the run, no wait |
| `ptrace`, `mount`, `unshare(CLONE_NEWUSER)` | SV |
| C++ template explosion | CE within the compile limits |
| 200 000 compiler errors | CE, log ≤ 16 KiB |
| writing fake answer or verdict files, printing "verdict: OK" | WA |
| segfault, non-zero exit, abort, Python `SystemExit(1)`, deep recursion | RE |
| syntax errors, C++ and Python | CE |
| `kill -9` of the runner mid-run | all sandbox processes gone within 3 s; restarted runner removes the stale cgroup and directory; next run OK |

## Deployment rules (brief 6.2)

- Never mount `docker.sock`. Development and CI use a privileged container with `--cgroupns=private`; production
  (phase 10) runs `sandbox-runner` as a systemd service with `Delegate=yes` on a dedicated judge VM.
- The judge VM holds no secrets except the judge's own Redis credential and read-only access to tests; outbound
  network only to Redis, object storage and telemetry. It never runs on the database machine.
- Slots: one per dedicated logical CPU in `cpus`; keep CPU 0 (or one core) for the runner and the kernel. On SMT
  machines use one logical CPU per physical core (see [measurement](../performance/measurement.md)).

## Residual risk

Containers and namespaces share the host kernel. A kernel bug reachable through the allowed system calls can break
out of every layer above. The short allow-list, the unprivileged outside uids and the secret-free judge VM reduce
the damage. They do not remove the risk (ADR-0003, threat model residual risk 1).
