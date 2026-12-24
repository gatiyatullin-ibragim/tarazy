#!/usr/bin/env bash
# Every schema is valid draft 2020-12; every valid fixture passes; every invalid fixture fails.
set -euo pipefail
cd "$(dirname "$0")/../../contracts/v1"

status=0
for schema in *.schema.json; do
  check-jsonschema --check-metaschema "$schema" > /dev/null
  name="${schema%.schema.json}"
  for f in fixtures/"$name"/valid/*.json; do
    if ! check-jsonschema --schemafile "$schema" "$f" > /dev/null; then
      echo "FAIL: $f should be valid"; status=1
    fi
  done
  for f in fixtures/"$name"/invalid/*.json; do
    if check-jsonschema --schemafile "$schema" "$f" > /dev/null 2>&1; then
      echo "FAIL: $f should be rejected"; status=1
    fi
  done
  echo "ok: $name"
done
exit "$status"
