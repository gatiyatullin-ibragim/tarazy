#!/usr/bin/env bash
# Run a command in the pinned Node image with web/ mounted: npm ci, npm run build, eslint, tsc.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
tty=(); [ -t 0 ] && [ -t 1 ] && tty=(-it)
exec docker run --rm ${tty[@]+"${tty[@]}"} -u "$(id -u):$(id -g)" \
  -v "$root/web:/app" -v tarazy-npm-cache:/tmp/npm -e npm_config_cache=/tmp/npm -e HOME=/tmp \
  -w /app node:26.15.1-trixie-slim@sha256:a74d637856659a6f5bb7e8e815a0c9c0be1901711ae0d0279c1e8a53e8d0c27e "$@"
