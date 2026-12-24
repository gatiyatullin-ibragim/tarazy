.DEFAULT_GOAL := help
SHELL := /usr/bin/env bash

.PHONY: help doctor

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  %-10s %s\n",$$1,$$2}'

doctor: ## Check that this machine can run the sandbox (kernel, cgroups v2, userns, seccomp)
	@bash scripts/doctor/doctor.sh
