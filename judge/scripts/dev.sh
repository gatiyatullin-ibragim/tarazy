#!/usr/bin/env bash
# Usage: judge/scripts/dev.sh [--privileged] <command...>
# Runs a command in the judge image with the repository at /src and persistent cargo caches.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
image=tarazy-judge:dev
priv=()
if [ "${1:-}" = "--privileged" ]; then
  # The sandbox needs to create namespaces and its own cgroups: privileged + private cgroup namespace.
  priv=(--privileged --cgroupns=private)
  shift
fi
TARAZY_ENV=(-e TARAZY_TEST_LANGUAGES="${TARAZY_TEST_LANGUAGES:-0}")
tty=()
[ -t 0 ] && [ -t 1 ] && tty=(-it)
exec docker run --rm ${TARAZY_ENV[@]+"${TARAZY_ENV[@]}"} ${tty[@]+"${tty[@]}"} ${priv[@]+"${priv[@]}"} \
  -v "$root:/src" \
  -v tarazy-cargo-registry:/usr/local/cargo/registry \
  -v tarazy-cargo-target:/cargo-target \
  -e CARGO_TERM_COLOR="${CARGO_TERM_COLOR:-auto}" \
  -w /src/judge "$image" "$@"
