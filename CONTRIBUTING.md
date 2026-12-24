# Contributing

## Setup
Requirements: Docker with Compose v2, GNU make, bash, openssl. Nothing else on the host: PHP, Composer and Node run in containers.

```sh
make up      # first run: generates .env with random secrets, builds, installs, migrates; http://localhost:8080
make seed    # optional fictional demo accounts; password is DEMO_PASSWORD in .env
make test    # Pest (unit, contract, architecture, feature) and the frontend build
make lint    # Pint, Larastan, ESLint
```
The sandbox needs Linux; `make doctor` explains what your machine supports.

## Rules
- Conventional Commits (`feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `build:`, `ci:`, `chore:`).
- Short branches, one pull request per change, squash merge. `ci-gate` must be green.
- Modules talk only through their `Contracts` namespace; the architecture test enforces the allowed edges.
- No `TODO` in the main path, no empty `catch`, no skipped tests. Unfinished work goes to `docs/KNOWN_LIMITATIONS.md`.
- Numbers in docs come with how they were measured, or say "not measured".
- Demo data is original and fictional. Never commit real student data or secrets.
