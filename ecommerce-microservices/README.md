# haat. — polyglot e-commerce microservices

**haat.** (হাট, a village market) is a hyper-local online store for Bangladesh in the style of Chaldal and Amazon: groceries, fresh produce, electronics, baby care and personal care, delivered in one-hour slots from four city hubs, with flash sales that never oversell, typo-tolerant instant search and live order tracking.

It is a production-style microservices platform: Express/TypeScript and Laravel services, one data store per bounded context, RabbitMQ between them, an Nginx TLS edge with an Express API gateway in front, a Nuxt 3 storefront, and a Spark + Airflow data lake behind.

| Read | For |
| --- | --- |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | diagrams, bounded contexts, data stores, sagas, the production-bug checklist |
| [docs/CONTRACTS.md](docs/CONTRACTS.md) | every API, event, header, error code, queue and Redis key (the binding specification) |
| [contracts/graphql/schema.graphql](contracts/graphql/schema.graphql) | the GraphQL aggregator schema |
| each service's `README.md` | endpoints, events, settings, tests |

## Services

| Service | Stack | Data | Path |
| --- | --- | --- | --- |
| edge-proxy | Nginx 1.31 (TLS, HSTS, slow-client guards) | — | `gateway/nginx` |
| api-gateway | Express 5 + TypeScript (rate limits, IP bans, geo-block, JWT, breakers) | Redis | `gateway/api-gateway` |
| auth-service | Express 5 + TypeScript | PostgreSQL `auth_db`, Redis | `services/auth-service` |
| catalog-service + worker | Express 5 + TypeScript + GraphQL | MongoDB, Elasticsearch, Redis | `services/catalog-service` |
| realtime-service (×2) | Socket.io 4 + Redis adapter | Redis | `services/realtime-service` |
| cart-order-service + worker + scheduler | Laravel 13 (PHP 8.4) | MySQL 8.4 | `services/cart-order-service` |
| inventory-service + worker + scheduler | Laravel 13 + Redis Lua | PostgreSQL `inventory_db`, Redis | `services/inventory-service` |
| payment-service + worker + scheduler | Laravel 13 | PostgreSQL `payment_db` | `services/payment-service` |
| notification-service + worker + scheduler | Laravel 13 | Cassandra, Redis | `services/notification-service` |
| storefront | Nuxt 3 + Pinia + Tailwind (SSR) | — | `frontend/storefront` |
| lake-ingestor, Spark jobs, Airflow, analytics-api | Python 3.12, PySpark 4.0, Airflow 3.1, FastAPI | S3-compatible lake, PostgreSQL `analytics_db` | `analytics/` |

## Run it

Needs Docker with Compose v2 and `openssl`. The core platform uses about 8 GB of memory.

```bash
make up            # creates .env with random secrets, keys and a TLS certificate, then builds and starts the core
make ps            # wait until every service is healthy (first start seeds data: about 2–3 minutes)
make smoke         # end-to-end check with a PASS/FAIL table
```

| URL | What |
| --- | --- |
| https://localhost:9443 | Storefront, `/api/v1/*` and `/graphql` (self-signed certificate; http://localhost:9080 also works) |
| http://localhost:15673 | RabbitMQ management (`RABBITMQ_USER` / `RABBITMQ_PASSWORD` from `.env`) |
| http://localhost:8026 | Mailpit: every e-mail the platform sends |
| http://localhost:3300 · :9090 · :5601 | Grafana · Prometheus · Kibana (`make up-observability`) |
| http://localhost:8081 | Airflow (`make up-analytics`; `admin` / `AIRFLOW_ADMIN_PASSWORD`) |

**Accounts** (password `SEED_DEFAULT_PASSWORD`, default `Haat@2026!`): `admin@example.com` (Platform Administrator), `ops@example.com` (Operations Manager), `catalog@example.com`, `finance@example.com`, `support@example.com`, `customer@example.com`, and 1,000 seeded customers (`firstname.lastname.NNNN@example.com`).

**Demo data:** about 220 products and 450 SKUs across five departments; stock split 45 / 25 / 20 / 10 % across DHK-01 Tejgaon, DHK-02 Uttara, CTG-01 Agrabad and SYL-01 Zindabazar; a live flash sale on a 43" 4K TV with exactly 50 units; coupons `WELCOME10`, `SAVE100`, `BIGBASKET15`, `EID2027`.

| Profile | Command | Adds |
| --- | --- | --- |
| core | `make up` | everything needed to shop |
| analytics | `make up-analytics` | object store, lake ingestion, Spark + Airflow pipeline, analytics API, admin dashboards |
| observability | `make up-observability` | Prometheus, Grafana dashboards, Kibana with Filebeat |
| testing | used by `make load-*` and `make postman` | k6, Newman, qa-runner |

## Test

| Command | What |
| --- | --- |
| `make test` | every unit and feature suite, each run in its own toolchain container (the host needs only Docker) |
| `make test-inventory` | one suite (`./scripts/test.sh --list` names them) |
| `make test-integration-inventory` | integration suite against throwaway databases (concurrency, constraints, Lua) |
| `make smoke` | health, sign-in, token rotation and replay detection, search, cart, idempotent checkout, signed webhook, tracking |
| `make resilience` | stops inventory and Elasticsearch to show breakers and fallbacks, poisons a queue to show retries and the DLQ |
| `make load-flash` | k6: 500 customers race for the last 50 units; passes only with exactly 50 successes and no oversell |
| `make load-checkout` | k6: 20 identical checkouts with one Idempotency-Key; one order, one payment, one ledger transaction |
| `make load-search` | k6: search, GraphQL and suggestions under load; p95 below 150 ms |
| `make load-ratelimit` | k6: 429s from the token bucket, then an automatic IP ban, then the ban is lifted |
| `make postman` | Postman collection via Newman, including negative security tests |

## Operate

| Task | Command |
| --- | --- |
| Follow logs | `make logs s=inventory-worker` |
| Re-seed (idempotent) | `make seed` |
| Million-row benchmark data (orders, ledger, delivery logs) | `make seed-benchmark N=1000000` |
| Rebuild the search index without downtime | `make reindex` |
| Dead-letter queue depths / replay after a fix | `make dlq-stats s=cart-order` / `make dlq-replay s=cart-order q=cart-order.events` |
| Check the ledger balances | `make ledger-verify` |
| Render the Kubernetes overlays | `make k8s` |
| Stop / wipe all data | `make down` / `make reset` |

Each Laravel service runs as an API container (migrates its own database on start), a `-worker` (`messaging:work`: outbox relay plus event consumer with retry and DLQ) and a `-scheduler` (expiry sweeps, flash-sale lifecycle, lake exports).

## Development compromises

One PostgreSQL server and one Redis hold several owners' data (separate roles and key prefixes), single-node Elasticsearch, MongoDB and Cassandra, a self-signed certificate, SeaweedFS as the S3-compatible lake, Spark in local mode, and sandbox payment providers that sign real-format webhooks. [ARCHITECTURE.md §12](docs/ARCHITECTURE.md#12-development-compromises) lists the production equivalent of each.
