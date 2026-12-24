#!/usr/bin/env bash
# Runs inside the privileged judge container: builds, starts sandbox-runner, then runs "$@".
set -euo pipefail
cd /src/judge

cargo build --release --locked --quiet --bins
bin=/cargo-target/release

ncpu=$(nproc)
# One slot per CPU except CPU 0, which stays for the runner, the tests and the kernel. At most 8.
cpus=$(seq -s, 1 $(( ncpu > 8 ? 8 : ncpu - 1 )))
mkdir -p /etc/tarazy/languages /run/tarazy /var/lib/tarazy/runs
cp languages/*.toml /etc/tarazy/languages/
# The hostile suite adds test-only languages (a shell under the compile profile).
if [ "${TARAZY_TEST_LANGUAGES:-0}" = 1 ]; then cp languages-test/*.toml /etc/tarazy/languages/; fi
cat > /etc/tarazy/runner.toml <<CONF
socket = "/run/tarazy/runner.sock"
socket_mode = 0o660
allowed_uids = [0]
rootfs = "/opt/tarazy/rootfs"
runs_dir = "/var/lib/tarazy/runs"
languages_dir = "/etc/tarazy/languages"
cpus = [${cpus}]
uid_base = 200000
CONF

"$bin/sandbox-runner" --config /etc/tarazy/runner.toml 2> /var/log/sandbox-runner.log &
runner=$!
for _ in $(seq 100); do [ -S /run/tarazy/runner.sock ] && break; sleep 0.05; done
if [ ! -S /run/tarazy/runner.sock ]; then cat /var/log/sandbox-runner.log >&2; exit 1; fi
export PATH="$bin:$PATH" TARAZY_RUNNER_PID=$runner

status=0
"$@" || status=$?
kill "$runner" 2>/dev/null || true
wait "$runner" 2>/dev/null || true
if [ "$status" -ne 0 ]; then
  echo "--- sandbox-runner log" >&2
  tail -n 50 /var/log/sandbox-runner.log >&2
  # Seccomp kills are audited by the kernel (type=1326) with the syscall number of this architecture.
  echo "--- seccomp denials (dmesg)" >&2
  dmesg 2>/dev/null | grep 'type=1326' | grep -o 'comm=.*syscall=[0-9]*' | sort | uniq -c >&2 || true
fi
exit "$status"
