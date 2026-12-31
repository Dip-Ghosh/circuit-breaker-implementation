#!/usr/bin/env bash
# Seeds the running stack in dependency order. Every step is idempotent, so it is safe to re-run.
#
#   scripts/seed.sh                       base data: staff and customers, catalogue + search index,
#                                         hub stock (45/25/20/10 %) and flash sales, coupons
#   scripts/seed.sh --benchmark [N]       also N historical orders (MySQL), N ledger payments
#                                         (PostgreSQL) and N delivery logs (Cassandra); default 1 000 000
#   scripts/seed.sh --benchmark-only [N]  only the benchmark data
#   scripts/seed.sh --reindex             rebuild the Elasticsearch index from MongoDB (alias swap)
#
# With SEED_ON_BOOT=true (the default) the services already seed themselves on first start;
# this script is for re-seeding, for stacks started with SEED_ON_BOOT=false, and for benchmarks.
set -euo pipefail
cd "$(dirname "$0")/.."

base=true benchmark=false reindex_only=false count=1000000
while (($#)); do
  case "$1" in
    --benchmark) benchmark=true; [[ ${2:-} =~ ^[0-9]+$ ]] && { count=$2; shift; } ;;
    --benchmark-only) base=false; benchmark=true; [[ ${2:-} =~ ^[0-9]+$ ]] && { count=$2; shift; } ;;
    --reindex) base=false; reindex_only=true ;;
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

# shellcheck disable=SC1091
[[ -f .env ]] && { set -a; source .env; set +a; }
dc() { docker compose "$@"; }
step() { printf '\n\033[1;35m▸ %s\033[0m\n' "$*"; }

wait_healthy() {
  local svc id status
  for svc in "$@"; do
    id=$(dc ps -q "$svc" 2>/dev/null || true)
    [[ -n $id ]] || { echo "$svc is not running. Start the stack first: make up" >&2; exit 1; }
    for _ in $(seq 1 90); do
      status=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$id")
      [[ $status == healthy || $status == running ]] && break
      sleep 2
    done
    [[ $status == healthy || $status == running ]] || { echo "$svc did not become healthy ($status)" >&2; exit 1; }
  done
}

if $reindex_only; then
  wait_healthy catalog-service
  step "Rebuilding the search index (new index, bulk load, atomic alias swap)"
  dc exec -T catalog-service npm run --silent reindex
  exit 0
fi

if $base; then
  wait_healthy auth-service catalog-service inventory-service cart-order-service payment-service

  step "Accounts: staff (admin@, ops@, catalog@, finance@, support@, customer@example.com) + ${SEED_CUSTOMERS:-1000} customers"
  dc exec -T auth-service npm run --silent seed -- --customers="${SEED_CUSTOMERS:-1000}"

  step "Catalogue: five departments into MongoDB (with product.created events), then the search index"
  dc exec -T catalog-service npm run --silent seed
  dc exec -T catalog-service npm run --silent reindex

  step "Stock across DHK-01, DHK-02, CTG-01, SYL-01 and the demo flash sales"
  dc exec -T inventory-service php artisan inventory:seed --no-interaction

  step "Coupons (WELCOME10, SAVE100, BIGBASKET15, EID2027)"
  dc exec -T cart-order-service php artisan db:seed --force --no-interaction
fi

if $benchmark; then
  wait_healthy cart-order-service payment-service notification-service
  step "Benchmark data: $count rows each into MySQL, PostgreSQL and Cassandra (in parallel)"
  logdir=$(mktemp -d)
  dc exec -T cart-order-service php artisan benchmark:seed-orders --count="$count" --chunk=5000 --months=24 >"$logdir/orders.log" 2>&1 & p1=$!
  dc exec -T payment-service php artisan benchmark:seed-ledger --count="$count" --chunk=5000 --months=24 >"$logdir/ledger.log" 2>&1 & p2=$!
  dc exec -T notification-service php artisan benchmark:seed-delivery-logs --count="$count" --days=180 >"$logdir/deliveries.log" 2>&1 & p3=$!
  rc=0
  for pair in "orders:$p1" "ledger:$p2" "deliveries:$p3"; do
    name=${pair%%:*}; pid=${pair##*:}
    if wait "$pid"; then echo "✓ $name: $(tail -n 1 "$logdir/$name.log")"; else rc=1; echo "✗ $name failed:"; tail -n 20 "$logdir/$name.log"; fi
  done
  rm -rf "$logdir"
  ((rc == 0)) || exit "$rc"

  step "Checking the ledger still balances"
  dc exec -T payment-service php artisan ledger:verify
fi

step "Done"
