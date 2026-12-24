#!/usr/bin/env bash
# Creates .env from .env.example with fresh random secrets. Idempotent: an existing .env is left alone.
set -euo pipefail
cd "$(dirname "$0")/../.."

if [[ -f .env ]]; then
  echo ".env exists, keeping it"
  exit 0
fi

rand() { openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c "$1"; }

umask 077
{
  while IFS= read -r line; do
    case "$line" in
      APP_KEY=) echo "APP_KEY=base64:$(openssl rand -base64 32)" ;;
      *=CHANGE_ME_HEX32) echo "${line%%=*}=$(openssl rand -hex 32)" ;;
      *=CHANGE_ME) echo "${line%%=*}=$(rand 32)" ;;
      *) echo "$line" ;;
    esac
  done < .env.example
  echo "UID=$(id -u)"
  echo "GID=$(id -g)"
} > .env
echo "created .env with generated secrets (mode 600)"
