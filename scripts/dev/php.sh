#!/usr/bin/env bash
# Run a command in the PHP dev image with web/ mounted, without a running stack: composer, artisan, pest, pint, phpstan.
#   scripts/dev/php.sh composer install
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
tty=(); [ -t 0 ] && [ -t 1 ] && tty=(-it)
exec docker run --rm ${tty[@]+"${tty[@]}"} \
  -v "$root/web:/app" -v tarazy-composer-cache:/tmp/composer -e COMPOSER_HOME=/tmp/composer \
  -w /app tarazy-php:dev "$@"
