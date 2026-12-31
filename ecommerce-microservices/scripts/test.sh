#!/usr/bin/env bash
# Runs test suites inside the same toolchain as each service's image, so the host needs only Docker.
#
#   scripts/test.sh all                      every unit/feature suite
#   scripts/test.sh auth catalog inventory   chosen suites
#   scripts/test.sh --list                   suite names
#
# Integration suites (real PostgreSQL, MySQL, Redis, MongoDB, Cassandra) are run per service with
# `scripts/test.sh --integration <suite>`; they start throwaway containers named haat-it-* and remove them.
set -euo pipefail
cd "$(dirname "$0")/.."

NODE_IMAGE=${NODE_IMAGE:-node:22-alpine}
PHP_IMAGE=${PHP_IMAGE:-serversideup/php:8.4-fpm-nginx-alpine}
PY_IMAGE=${PY_IMAGE:-public.ecr.aws/docker/library/python:3.12-slim}
UIDGID="$(id -u):$(id -g)"

declare -A SUITES=(
  [gateway]="node gateway/api-gateway"
  [auth]="node services/auth-service"
  [catalog]="node services/catalog-service"
  [realtime]="node services/realtime-service"
  [storefront]="node frontend/storefront"
  [cart-order]="php services/cart-order-service"
  [inventory]="php services/inventory-service"
  [payment]="php services/payment-service"
  [notification]="php services/notification-service"
  [lake-ingestor]="python analytics/lake-ingestor"
  [analytics-api]="python analytics/analytics-api"
)
ORDER=(gateway auth catalog realtime storefront cart-order inventory payment notification lake-ingestor analytics-api)

node_suite() {
  docker run --rm --user "$UIDGID" -e HOME=/tmp -e npm_config_cache=/tmp/.npm -e CI=true \
    -v "$PWD/$1:/app" -w /app "$NODE_IMAGE" \
    sh -c '[ -d node_modules ] || npm ci --no-audit --no-fund; npm test'
}

php_suite() {
  docker run --rm --user "$UIDGID" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
    -v "$PWD/$1:/var/www/html" -w /var/www/html --entrypoint sh "$PHP_IMAGE" \
    -c '[ -d vendor ] || composer install --no-interaction --no-progress; php artisan test --exclude-group=integration'
}

python_suite() {
  docker run --rm --user "$UIDGID" -e HOME=/tmp -e PIP_CACHE_DIR=/tmp/.pip \
    -v "$PWD/$1:/app" -w /app "$PY_IMAGE" \
    sh -c 'python -m venv /tmp/venv && /tmp/venv/bin/pip install -q -r requirements-dev.txt && /tmp/venv/bin/python -m pytest -q'
}

run_suite() {
  local name=$1 kind dir
  read -r kind dir <<<"${SUITES[$name]:?unknown suite: $name (see --list)}"
  [[ -d $dir ]] || { echo "skip $name: $dir does not exist"; return 0; }
  echo "=== $name ($dir)"
  "${kind}_suite" "$dir"
}

integration_suite() {
  local name=$1 kind dir
  read -r kind dir <<<"${SUITES[$name]:?unknown suite: $name}"
  local runner="$dir/tests/integration/run.sh"
  [[ -x $runner ]] || runner="$dir/test/integration/run.sh"
  [[ -x $runner ]] || { echo "$name has no integration runner ($dir/test[s]/integration/run.sh)" >&2; return 1; }
  echo "=== $name integration"
  "$runner"
}

case "${1:-}" in
  ""|-h|--help) sed -n '2,10p' "$0"; exit 0 ;;
  --list) printf '%s\n' "${ORDER[@]}"; exit 0 ;;
  --integration) shift; for s in "$@"; do integration_suite "$s"; done; exit 0 ;;
  all) set -- "${ORDER[@]}" ;;
esac

failed=()
for s in "$@"; do run_suite "$s" || failed+=("$s"); done
if ((${#failed[@]})); then echo "FAILED: ${failed[*]}" >&2; exit 1; fi
echo "All selected suites passed: $*"
