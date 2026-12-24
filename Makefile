.DEFAULT_GOAL := help
SHELL := /usr/bin/env bash

COMPOSE := docker compose
RUN_PHP := $(COMPOSE) run --rm --no-deps -T web
RUN_PHP_DB := $(COMPOSE) run --rm -T web
NODE := scripts/dev/node.sh

JUDGE := judge/scripts/dev.sh
HOSTILE := cargo test --release --locked -p tarazy-judge --features hostile --test hostile -- --test-threads=1
RUNS ?= 30

.PHONY: help doctor up down reset deps assets migrate seed hot test test-php test-front lint fix logs sh \
	judge-image judge-lint judge-test judge-hostile judge-calibrate judge-shell

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  %-16s %s\n",$$1,$$2}'

doctor: ## Check that this machine can run the sandbox (kernel, cgroups v2, userns, seccomp)
	@bash scripts/doctor/doctor.sh

up: ## From a clean clone: create .env, build, install, migrate, start on http://localhost:8080
	@scripts/dev/init-env.sh
	$(COMPOSE) build web
	$(MAKE) deps assets
	$(COMPOSE) up -d --wait postgres valkey mailpit garage
	$(MAKE) migrate
	$(COMPOSE) up -d --wait web caddy
	@echo "Tarazy: http://localhost:8080   mail: http://localhost:8025"

down: ## Stop containers (data volumes are kept)
	$(COMPOSE) --profile hot down

reset: ## Stop containers and delete all local data volumes
	$(COMPOSE) --profile hot down -v

deps: ## Install PHP and npm dependencies from the lock files
	$(RUN_PHP) composer install --no-interaction --no-progress
	$(NODE) npm ci --no-audit --no-fund

assets: ## Build the frontend once
	$(NODE) npm run build

hot: ## Vite dev server with hot reload on :5173
	$(COMPOSE) --profile hot up vite

migrate: ## Run database migrations
	$(RUN_PHP_DB) php artisan migrate --force

seed: ## Create the fictional demo accounts (password: DEMO_PASSWORD in .env)
	$(RUN_PHP_DB) php artisan db:seed --force

test: test-php test-front ## All tests

test-php: ## Pest: unit, feature, architecture (needs postgres)
	$(COMPOSE) up -d --wait postgres valkey
	$(RUN_PHP_DB) php artisan test --compact

test-front: ## TypeScript check and frontend build
	$(NODE) npm run typecheck
	$(NODE) npm run build

lint: ## Pint (check), Larastan, ESLint
	$(RUN_PHP) vendor/bin/pint --test
	$(RUN_PHP) vendor/bin/phpstan analyse --no-progress --memory-limit=1G
	$(NODE) npm run lint

fix: ## Apply Pint formatting and ESLint fixes
	$(RUN_PHP) vendor/bin/pint
	$(NODE) npm run lint -- --fix

logs: ## Follow logs of all services
	$(COMPOSE) logs -f

sh: ## Shell in the PHP container
	$(COMPOSE) run --rm web bash

# Judge (Rust). Everything runs in the judge image. The sandbox needs a privileged container with its own
# cgroup namespace, never docker.sock. See docs/security/sandbox.md.
judge-image: ## Build the judge image (Rust toolchain + sandbox rootfs)
	docker build -t tarazy-judge:dev judge

judge-lint: judge-image ## rustfmt check, clippy with warnings denied
	$(JUDGE) sh -c 'cargo fmt --all --check && cargo clippy --locked --all-targets --all-features -- -D warnings'

judge-test: judge-image ## Judge unit, property and contract tests
	$(JUDGE) cargo test --locked --workspace

judge-hostile: judge-image ## Brief 6.5 hostile suite against a real sandbox-runner
	TARAZY_TEST_LANGUAGES=1 $(JUDGE) --privileged scripts/in-container.sh $(HOSTILE)

judge-calibrate: judge-image ## Timing spread of a CPU-bound reference (RUNS=30)
	$(JUDGE) --privileged scripts/in-container.sh judge --languages /etc/tarazy/languages calibrate --runs $(RUNS)

judge-shell: judge-image ## Shell in a privileged judge container with sandbox-runner running
	$(JUDGE) --privileged scripts/in-container.sh bash
