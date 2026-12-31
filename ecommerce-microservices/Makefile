# haat. developer commands. `make help` lists them.
SHELL := /usr/bin/env bash
COMPOSE := docker compose
CORE := --profile core
ANALYTICS := $(CORE) --profile analytics
OBSERVABILITY := $(CORE) --profile observability
ALL := $(CORE) --profile analytics --profile observability
TESTING := --profile testing
N ?= 1000000

.DEFAULT_GOAL := help
.PHONY: help setup build up up-analytics up-observability up-all down reset ps logs \
        seed seed-benchmark reindex test \
        smoke resilience load-flash load-ratelimit load-search load-checkout load postman \
        dlq-stats dlq-replay ledger-verify k8s

help:                ## list commands
	@grep -hE '^[a-z0-9%-]+:.*## ' $(MAKEFILE_LIST) | sed -E 's/:.*## /\t/' | awk -F'\t' '{printf "  \033[35m%-22s\033[0m %s\n", $$1, $$2}'

setup:               ## create .env with random secrets, JWT keys, TLS cert, Mongo key file, broker account
	./scripts/setup.sh

build: setup         ## build every image of the core profile
	$(COMPOSE) $(CORE) build

up: setup            ## start the core platform (https://localhost:9443)
	$(COMPOSE) $(CORE) up -d --build

up-analytics: setup  ## core + data lake, Spark/Airflow pipeline and analytics API (turns on CDC exports)
	LAKE_EXPORT_ENABLED=true $(COMPOSE) $(ANALYTICS) up -d --build

up-observability: setup ## core + Prometheus, Grafana, Kibana, Filebeat
	$(COMPOSE) $(OBSERVABILITY) up -d --build

up-all: setup        ## everything (needs about 12 GB of free memory)
	LAKE_EXPORT_ENABLED=true $(COMPOSE) $(ALL) up -d --build

down:                ## stop every container (data is kept)
	$(COMPOSE) $(ALL) $(TESTING) down --remove-orphans

reset:               ## stop and DELETE all data volumes of this project (asks first)
	@read -r -p "Delete every haat. database, queue and index volume? [y/N] " a; [[ $$a == y || $$a == Y ]]
	$(COMPOSE) $(ALL) $(TESTING) down -v --remove-orphans

ps:                  ## container status
	$(COMPOSE) $(ALL) ps

logs:                ## follow logs: make logs s=inventory-worker
	$(COMPOSE) $(ALL) logs -f --tail=200 $(s)

seed:                ## re-run the idempotent base seeders in dependency order
	./scripts/seed.sh

seed-benchmark:      ## million-row orders, ledger and delivery logs: make seed-benchmark N=1000000
	./scripts/seed.sh --benchmark-only $(N)

reindex:             ## rebuild the Elasticsearch index with a zero-downtime alias swap
	./scripts/seed.sh --reindex

test:                ## every unit/feature suite, each in its own toolchain container
	./scripts/test.sh all

test-%:              ## one suite: make test-inventory (names: ./scripts/test.sh --list)
	./scripts/test.sh $*

test-integration-%:  ## integration suite against throwaway databases: make test-integration-inventory
	./scripts/test.sh --integration $*

smoke:               ## end-to-end smoke test with a PASS/FAIL table (stack must be up)
	./tests/automation/smoke_test.sh

resilience:          ## stops inventory and Elasticsearch, poisons a queue, checks breakers and the DLQ
	./tests/automation/test_dlq_and_circuit_breaker.sh

load-flash:          ## k6: 500 customers race for the last 50 units (expects exactly 50 successes)
	$(COMPOSE) $(TESTING) run --rm k6 run /scripts/k6/flash_sale_race.js

load-ratelimit:      ## k6: token-bucket 429s, then an automatic IP ban (403), then unban
	$(COMPOSE) $(TESTING) run --rm k6 run /scripts/k6/rate_limit_and_ip_ban.js

load-search:         ## k6: search, GraphQL and suggest under load (p95 < 150 ms)
	$(COMPOSE) $(TESTING) run --rm k6 run /scripts/k6/catalog_search_stress.js

load-checkout:       ## k6: concurrent duplicate checkouts with one Idempotency-Key (one order, one payment)
	$(COMPOSE) $(TESTING) run --rm k6 run /scripts/k6/idempotent_checkout.js

load: load-flash load-checkout load-search load-ratelimit ## all four k6 scenarios (rate limit last: it bans)

postman:             ## Postman collection through Newman (happy paths + negative security tests)
	$(COMPOSE) $(TESTING) run --rm newman run haat.postman_collection.json -e haat.local.postman_environment.json --insecure

dlq-stats:           ## dead-letter queue depths: make dlq-stats s=cart-order
	$(COMPOSE) exec $(s)-worker php artisan messaging:dlq-stats

dlq-replay:          ## move dead letters back after a fix: make dlq-replay s=cart-order q=cart-order.events
	$(COMPOSE) exec $(s)-worker php artisan messaging:replay-dlq --queue=$(q)

ledger-verify:       ## prove every ledger transaction balances and the trial balance is zero
	$(COMPOSE) exec payment-service php artisan ledger:verify

k8s:                 ## render the Kubernetes overlays (needs kubectl)
	kubectl kustomize k8s/overlays/staging >/dev/null && kubectl kustomize k8s/overlays/production >/dev/null && echo "overlays render"
