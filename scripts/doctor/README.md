# Sandbox host requirements

`make doctor` checks them all and prints a `FIX:` line for every failure.

| Requirement | Why | Minimum |
|---|---|---|
| Linux kernel | `memory.peak` 5.19, `cgroup.kill` 5.14, `CLONE_INTO_CGROUP` 5.7 | 5.19, recommended 6.1+ |
| cgroups v2 unified hierarchy with `cpu cpuset memory pids` | per-run limits, CPU time from `cpu.stat`, peak memory, kill the whole tree | |
| A delegated, empty cgroup subtree | a non-root cgroup can enable controllers for children only while it holds no processes | systemd `Delegate=yes` |
| User, pid, mount, net, ipc, uts, cgroup namespaces | isolation layers of section 6.1 | |
| seccomp with `kill_process` | allow-list filters, `SV` verdict | 4.14 |

## Where to run it

| Host | How | Notes |
|---|---|---|
| Linux | natively | Ubuntu 23.10+ restricts unprivileged user namespaces with AppArmor; the doctor explains it |
| macOS | Lima VM: `brew install lima && limactl start --name=tarazy scripts/doctor/lima.yaml` | Apple silicon runs arm64 Linux: correct for security tests, timings are not comparable with x86_64 production |
| macOS, quick look | Docker Desktop, privileged container | `make doctor` falls back to this when no VM exists. Dev only: production never runs the judge in Docker |
| Windows | WSL2 with `kernelCommandLine = cgroup_no_v1=all` in `.wslconfig` | then run `make doctor` inside WSL |

## systemd delegation (production and the Lima VM)

The judge service runs with `Delegate=yes`; systemd hands it an empty cgroup subtree.
The runner moves itself into `supervisor/` and creates one child per run under `runs/`.
The unit file arrives with the judge in phase 3 (`deploy/judge/tarazy-judge.service`).
