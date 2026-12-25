#!/usr/bin/env bash
# Creates .env from .env.example with fresh random secrets. Idempotent: an existing .env keeps its values;
# variables added to .env.example later are appended with fresh values.
set -euo pipefail
cd "$(dirname "$0")/../.."

rand() { openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c "$1"; }
value() { # line from .env.example -> line with generated secret
  local line=$1
  case "$line" in
    APP_KEY=) echo "APP_KEY=base64:$(openssl rand -base64 32)" ;;
    *=CHANGE_ME_HEX32) echo "${line%%=*}=$(openssl rand -hex 32)" ;;
    *=CHANGE_ME_GK) echo "${line%%=*}=GK$(openssl rand -hex 12)" ;;
    *=CHANGE_ME) echo "${line%%=*}=$(rand 32)" ;;
    *) echo "$line" ;;
  esac
}

umask 077
if [[ ! -f .env ]]; then
  {
    while IFS= read -r line; do value "$line"; done < .env.example
    echo "UID=$(id -u)"
    echo "GID=$(id -g)"
  } > .env
  echo "created .env with generated secrets (mode 600)"
  exit 0
fi

added=0
while IFS= read -r line; do
  [[ "$line" =~ ^[A-Z_][A-Z0-9_]*= ]] || continue
  name=${line%%=*}
  if ! grep -q "^${name}=" .env; then
    value "$line" >> .env
    added=$((added + 1))
  fi
done < .env.example
if (( added > 0 )); then echo ".env exists; appended $added new variables"; else echo ".env exists, keeping it"; fi
