#!/usr/bin/env bash
# make doctor: checks that this machine can run the Tarazy sandbox.
#
# The sandbox (sandbox-runner, phase 3) needs a Linux kernel with cgroups v2,
# user namespaces and seccomp. Every failed check prints a FIX line.
# Exit code: 0 = all required checks pass, 1 = at least one required check failed.
#
# Flags:
#   --linux-only   skip the macOS/WSL host detection (used inside VMs/containers)
set -u

REQUIRED_KERNEL="5.19"     # memory.peak (5.19), cgroup.kill (5.14), clone3 CLONE_INTO_CGROUP (5.7)
RECOMMENDED_KERNEL="6.1"
LINUX_ONLY=0
[ "${1:-}" = "--linux-only" ] && LINUX_ONLY=1

if [ -t 1 ]; then G=$'\e[32m'; R=$'\e[31m'; Y=$'\e[33m'; B=$'\e[1m'; N=$'\e[0m'; else G=; R=; Y=; B=; N=; fi
FAILS=0; WARNS=0
ok()   { printf '  %sok%s    %s\n' "$G" "$N" "$1"; }
warn() { printf '  %swarn%s  %s\n        FIX: %s\n' "$Y" "$N" "$1" "$2"; WARNS=$((WARNS+1)); }
fail() { printf '  %sFAIL%s  %s\n        FIX: %s\n' "$R" "$N" "$1" "$2"; FAILS=$((FAILS+1)); }
section() { printf '\n%s%s%s\n' "$B" "$1" "$N"; }

ver_ge() { # ver_ge A B  -> true if A >= B (numeric dotted compare)
  [ "$(printf '%s\n%s\n' "$2" "$1" | sort -t. -k1,1n -k2,2n -k3,3n | head -1)" = "$2" ]
}

# ---------------------------------------------------------------- host type
host_checks() {
  case "$(uname -s)" in
    Darwin)
      section "Host: macOS ($(uname -m))"
      printf '  The sandbox cannot run on macOS: it needs Linux namespaces and cgroups v2.\n'
      printf '  The web stack runs in Docker; the judge needs a Linux VM.\n'
      if command -v limactl >/dev/null 2>&1 && limactl list -q 2>/dev/null | grep -qx tarazy; then
        ok "Lima VM 'tarazy' exists; running the Linux checks inside it"
        limactl shell tarazy -- bash -s -- --linux-only < "$0"; exit $?
      fi
      if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        ok "Docker is running ($(docker info --format '{{.OperatingSystem}}, kernel {{.KernelVersion}}' 2>/dev/null))"
        printf '  Running the Linux checks inside the Docker VM kernel (dev only, see scripts/doctor/README.md).\n'
        docker run --rm -i --privileged --cgroupns=private debian:trixie-slim bash -s -- --linux-only < "$0"
        exit $?
      fi
      fail "no Linux environment found" \
        "start Docker Desktop, or create the VM: brew install lima && limactl start --name=tarazy scripts/doctor/lima.yaml"
      summary; exit 1 ;;
    Linux) : ;;
    *) fail "unsupported OS $(uname -s)" "use Linux, WSL2 on Windows, or a Linux VM on macOS"; summary; exit 1 ;;
  esac
}

# ---------------------------------------------------------------- linux checks
kernel_checks() {
  section "Kernel"
  local kv; kv="$(uname -r | sed -E 's/^([0-9]+\.[0-9]+(\.[0-9]+)?).*/\1/')"
  if grep -qiE 'microsoft|wsl' /proc/version 2>/dev/null; then
    ok "running under WSL2 ($(uname -r))"
  fi
  if ver_ge "$kv" "$RECOMMENDED_KERNEL"; then ok "kernel $(uname -r) (>= $RECOMMENDED_KERNEL)"
  elif ver_ge "$kv" "$REQUIRED_KERNEL"; then warn "kernel $(uname -r) works but is older than $RECOMMENDED_KERNEL" "upgrade to a distro kernel >= $RECOMMENDED_KERNEL (Debian 13, Ubuntu 24.04+)"
  else fail "kernel $(uname -r) < $REQUIRED_KERNEL: no memory.peak / cgroup.kill" "upgrade the kernel to >= $RECOMMENDED_KERNEL"; fi
  [ "$(uname -m)" = "x86_64" ] || warn "architecture $(uname -m): production judges are x86_64, timings here are not comparable" "use for development only"
}

cgroup_checks() {
  section "cgroups v2"
  local fstype; fstype="$(stat -fc %T /sys/fs/cgroup 2>/dev/null || echo none)"
  if [ "$fstype" != "cgroup2fs" ]; then
    fail "/sys/fs/cgroup is '$fstype', not cgroup2 (unified hierarchy)" \
      "boot with systemd.unified_cgroup_hierarchy=1 (WSL2: add 'kernelCommandLine = cgroup_no_v1=all' under [wsl2] in %UserProfile%\\.wslconfig, then 'wsl --shutdown')"
    return
  fi
  ok "unified cgroup2 hierarchy mounted"
  local ctrls; ctrls="$(cat /sys/fs/cgroup/cgroup.controllers 2>/dev/null)"
  for c in cpu cpuset memory pids; do
    case " $ctrls " in *" $c "*) ok "controller '$c' available" ;;
      *) fail "controller '$c' missing (have: $ctrls)" "enable it in the parent's cgroup.subtree_control or via systemd Delegate=yes" ;; esac
  done
  # Can we create a child cgroup and enable controllers in it? This is what sandbox-runner does.
  local base="/sys/fs/cgroup"
  if [ "$(id -u)" -ne 0 ]; then
    base="/sys/fs/cgroup$(awk -F: '$1=="0"{print $3}' /proc/self/cgroup)"
  fi
  # Controllers appear in a child only if the parent enables them in cgroup.subtree_control.
  # A non-root cgroup may do that only while it has no processes of its own ("no internal
  # processes" rule), so the runner keeps itself in a leaf. Inside a throwaway container we
  # reproduce that layout; on a real host we never move processes and report instead.
  local want="+cpu +cpuset +memory +pids"
  if ! echo "$want" > "$base/cgroup.subtree_control" 2>/dev/null; then
    if [ -e /.dockerenv ] || [ "${DOCTOR_IN_CONTAINER:-0}" = 1 ]; then
      mkdir -p "$base/doctor-init" 2>/dev/null
      while read -r pid; do echo "$pid" > "$base/doctor-init/cgroup.procs" 2>/dev/null; done < "$base/cgroup.procs"
      echo "$want" > "$base/cgroup.subtree_control" 2>/dev/null \
        && ok "enabled controllers in $base after moving processes to a leaf (container layout)" \
        || fail "cannot enable controllers in $base/cgroup.subtree_control" "run the container with --privileged --cgroupns=private"
    else
      fail "cannot enable '$want' in $base/cgroup.subtree_control (the cgroup holds processes or is not delegated)" \
        "run the judge as a systemd service with Delegate=yes so it owns an empty subtree (scripts/doctor/README.md)"
    fi
  else
    ok "controllers enabled in $base/cgroup.subtree_control"
  fi
  local probe="$base/tarazy-doctor-$$"
  if mkdir "$probe" 2>/dev/null; then
    ok "can create a child cgroup under $base"
    for f in memory.peak memory.events memory.swap.max cpu.stat cgroup.kill; do
      if [ -e "$probe/$f" ]; then ok "$f present"
      else
        case "$f" in
          memory.swap.max) warn "memory.swap.max missing: swap accounting is off" "boot with swapaccount=1, or run the judge host without swap" ;;
          memory.*|cpu.stat) fail "$f missing in child cgroup" "enable memory/cpu in $base/cgroup.subtree_control (echo '+memory +cpu +pids +cpuset' > .../cgroup.subtree_control)" ;;
          *) fail "$f missing" "kernel >= 5.14 is required for cgroup.kill" ;;
        esac
      fi
    done
    rmdir "$probe" 2>/dev/null || warn "could not remove $probe" "rmdir it by hand"
  else
    fail "cannot create a child cgroup under $base" \
      "run as root, or install the judge as a systemd service with Delegate=yes (see scripts/doctor/README.md)"
  fi
}

userns_checks() {
  section "User namespaces"
  local max; max="$(cat /proc/sys/user/max_user_namespaces 2>/dev/null || echo 0)"
  if [ "$max" -gt 0 ]; then ok "user.max_user_namespaces = $max"
  else fail "user namespaces disabled (max_user_namespaces=$max)" "sysctl -w user.max_user_namespaces=15000"; fi
  if [ -r /proc/sys/kernel/unprivileged_userns_clone ] && [ "$(cat /proc/sys/kernel/unprivileged_userns_clone)" = 0 ]; then
    warn "kernel.unprivileged_userns_clone=0 (Debian patch)" "sysctl -w kernel.unprivileged_userns_clone=1 (only needed if the runner is not started as root)"
  fi
  if [ -r /proc/sys/kernel/apparmor_restrict_unprivileged_userns ] && [ "$(cat /proc/sys/kernel/apparmor_restrict_unprivileged_userns)" = 1 ]; then
    warn "AppArmor restricts unprivileged user namespaces (Ubuntu 23.10+ default)" \
      "install the AppArmor profile for sandbox-runner from deploy/apparmor/ (phase 3), or for dev: sysctl -w kernel.apparmor_restrict_unprivileged_userns=0"
  fi
  if command -v unshare >/dev/null 2>&1; then
    if unshare --user --map-root-user --pid --fork --mount --net --ipc --uts true 2>/dev/null; then
      ok "can create user+pid+mount+net+ipc+uts namespaces"
    else
      if [ -e /.dockerenv ]; then
        fail "unshare of user/pid/mount/net/ipc/uts namespaces failed (Docker's default seccomp/AppArmor profile blocks it)" \
          "for development run the judge container with --privileged --cgroupns=private; production runs the judge on a VM, not in Docker"
      else
        fail "unshare of user/pid/mount/net/ipc/uts namespaces failed" "see the warnings above"
      fi
    fi
    if unshare --user --map-root-user --cgroup true 2>/dev/null; then ok "can create a cgroup namespace"
    else fail "cannot create a cgroup namespace" "same cause as the line above in most cases; otherwise kernel >= 4.6 is required"; fi
  else
    warn "unshare(1) not installed, namespace creation not tested" "install util-linux"
  fi
}

seccomp_checks() {
  section "seccomp and privileges"
  local mode; mode="$(awk '/^Seccomp:/{print $2}' /proc/self/status)"
  if [ -n "$mode" ]; then ok "seccomp supported (this shell's mode: $mode)"
  else fail "kernel has no seccomp" "use a kernel built with CONFIG_SECCOMP_FILTER=y"; fi
  local acts; acts="$(cat /proc/sys/kernel/seccomp/actions_avail 2>/dev/null)"
  for a in kill_process errno trap log; do
    case " $acts " in *" $a "*) ok "seccomp action '$a' available" ;;
      *) fail "seccomp action '$a' unavailable (have: ${acts:-unknown})" "kernel >= 4.14 required" ;; esac
  done
  if grep -q '^NoNewPrivs:' /proc/self/status; then ok "no_new_privs supported"; else fail "no_new_privs unsupported" "kernel >= 3.5 required"; fi
  if [ -r /proc/sys/kernel/yama/ptrace_scope ]; then ok "yama ptrace_scope = $(cat /proc/sys/kernel/yama/ptrace_scope)"; fi
}

measurement_checks() {
  section "Measurement fairness (informational, see docs/security/sandbox.md)"
  local n; n="$(nproc 2>/dev/null || echo '?')"; ok "$n CPUs visible"
  if [ -r /sys/devices/system/cpu/smt/active ]; then
    if [ "$(cat /sys/devices/system/cpu/smt/active)" = 1 ]; then
      warn "SMT (hyper-threading) is active: sibling threads skew timings" "in production give the judge whole cores or disable SMT (echo off > /sys/devices/system/cpu/smt/control)"
    else ok "SMT inactive"; fi
  fi
  local gov=/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor
  if [ -r "$gov" ]; then
    [ "$(cat $gov)" = performance ] && ok "cpufreq governor: performance" || warn "cpufreq governor: $(cat $gov)" "set 'performance' on judge hosts for stable timings"
  fi
  if command -v systemd-detect-virt >/dev/null 2>&1; then
    local v; v="$(systemd-detect-virt 2>/dev/null || true)"; [ -n "$v" ] && [ "$v" != none ] && warn "virtualised ($v): steal time can inflate wall time" "pin the VM's vCPUs or use dedicated-CPU instances in production"
  fi
  if [ "$(cat /proc/swaps 2>/dev/null | wc -l)" -gt 1 ]; then warn "swap is enabled on this host" "the runner sets memory.swap.max=0 per run; disable swap on dedicated judge hosts"; fi
}

tool_checks() {
  section "Tools"
  if command -v docker >/dev/null 2>&1; then
    docker compose version >/dev/null 2>&1 && ok "docker compose v2" || warn "docker present, compose v2 missing" "install the docker compose plugin"
  else
    printf '  info  docker not found inside this environment (fine inside the judge VM)\n'
  fi
}

summary() {
  printf '\n'
  if [ "$FAILS" -eq 0 ]; then printf '%sdoctor: all required checks passed%s (%d warnings)\n' "$G" "$N" "$WARNS"
  else printf '%sdoctor: %d required check(s) failed%s, %d warnings\n' "$R" "$FAILS" "$N" "$WARNS"; fi
}

[ "$LINUX_ONLY" -eq 1 ] || host_checks
section "Host: $(uname -s) $(uname -r) $(uname -m), uid $(id -u)"
kernel_checks; cgroup_checks; userns_checks; seccomp_checks; measurement_checks; tool_checks
summary
[ "$FAILS" -eq 0 ]
