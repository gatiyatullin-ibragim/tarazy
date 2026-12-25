#!/usr/bin/env bash
# Browser end-to-end tests (Playwright + axe) against the running stack (`make up`, `make seed`).
# The browser runs in the pinned Playwright image on the Compose network; nothing is installed on the host.
set -euo pipefail
cd "$(dirname "$0")/.."
IMAGE=mcr.microsoft.com/playwright:v1.66.1-noble@sha256:6e51ecafc37cbc4a35e851b5610767561f89e7f0de7d2e91032b74a24f854199
DEMO_PASSWORD=$(grep -E '^DEMO_PASSWORD=' .env | cut -d= -f2-)
export DEMO_PASSWORD
docker run --rm --init --ipc=host --network tarazy_default \
  -e DEMO_PASSWORD -e E2E_EMAIL -e CI \
  -v "$PWD/e2e:/e2e" -v tarazy-e2e-node-modules:/e2e/node_modules -w /e2e \
  "$IMAGE" sh -c 'npm ci --no-audit --no-fund >/dev/null && (node forward.mjs &) && sleep 0.3 && npx playwright test "$@"' e2e "$@"
