#!/usr/bin/env bash
# Idempotent Garage setup for development: single-node layout, the tests bucket, and two keys from .env:
# web-rw (read/write, used by the web app) and judge-ro (read only, used by judge-worker). ADR-0010.
set -euo pipefail
cd "$(dirname "$0")/../.."
# Read only the variables this script needs (sourcing .env would clash with bash's readonly UID).
env_get() { grep -m1 "^$1=" .env | cut -d= -f2-; }
S3_BUCKET=$(env_get S3_BUCKET)
S3_WEB_KEY_ID=$(env_get S3_WEB_KEY_ID); S3_WEB_SECRET=$(env_get S3_WEB_SECRET)
S3_JUDGE_KEY_ID=$(env_get S3_JUDGE_KEY_ID); S3_JUDGE_SECRET=$(env_get S3_JUDGE_SECRET)

g() { docker compose exec -T garage /garage "$@" 2>&1 | grep -v ' INFO ' ; }

for _ in $(seq 30); do g status > /dev/null && break; sleep 1; done
node=$(g status | awk '/HEALTHY NODES/{f=1;next} f && $1 ~ /^[0-9a-f]{16}$/ {print $1; exit}')
[ -n "$node" ] || { echo "garage: no healthy node"; exit 1; }

if g layout show | grep -q 'No nodes currently have a role'; then
  g layout assign -z dev -c 2G "$node" > /dev/null
  g layout apply --version 1 > /dev/null
  echo "garage: layout applied"
fi

bucket="${S3_BUCKET:?S3_BUCKET missing in .env}"
g bucket info "$bucket" > /dev/null 2>&1 || { g bucket create "$bucket" > /dev/null; echo "garage: bucket $bucket created"; }

import_key() { # name id secret perms...
  local name=$1 id=$2 secret=$3; shift 3
  g key info "$id" > /dev/null 2>&1 || { g key import --yes -n "$name" "$id" "$secret" > /dev/null; echo "garage: key $name imported"; }
  g bucket allow "$@" "$bucket" --key "$id" > /dev/null
}
import_key web-rw "$S3_WEB_KEY_ID" "$S3_WEB_SECRET" --read --write
import_key judge-ro "$S3_JUDGE_KEY_ID" "$S3_JUDGE_SECRET" --read
echo "garage: ready (bucket $bucket, keys web-rw and judge-ro)"
