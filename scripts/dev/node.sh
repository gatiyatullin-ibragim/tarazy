#!/usr/bin/env bash
# Run a command in the pinned Node image with web/ mounted: npm ci, npm run build, eslint, tsc.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
tty=(); [ -t 0 ] && [ -t 1 ] && tty=(-it)
# The npm cache is a host directory owned by the caller: a fresh named volume would be root-owned on Linux and
# npm, running as the caller's uid, could not write to it (Docker Desktop on macOS hides this).
mkdir -p "$root/.cache/npm"
exec docker run --rm ${tty[@]+"${tty[@]}"} -u "$(id -u):$(id -g)" \
  -v "$root/web:/app" -v "$root/.cache/npm:/tmp/npm" -e npm_config_cache=/tmp/npm -e HOME=/tmp \
  -w /app node:26.15.1-trixie-slim@sha256:a74d637856659a6f5bb7e8e815a0c9c0be1901711ae0d0279c1e8a53e8d0c27e "$@"
