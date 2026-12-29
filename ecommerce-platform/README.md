# haat. — e-commerce platform

A production-ready grocery shop built on **Laravel 13** (PHP 8.3+) as a monolith in domain layers, with a **Vue 3** storefront and admin dashboard. Transactions live in **PostgreSQL**, the product catalogue in **MongoDB**, reporting in a PostgreSQL **star-schema warehouse**.

It brings together everything built in `../laravel-app`: the e-commerce features, the circuit breaker and the token bucket rate limiter. It adds what a real deployment needs: hardened Docker images, health checks, security headers, static analysis, CI and runbooks.

**Everything runs in Docker.** There is one `docker-compose.yml` for your laptop, staging and production. Only `.env` changes between them. You do not need PHP, Composer or Node on your machine.

- [What is inside](#what-is-inside)
- [Requirements](#requirements)
- [Quick start](#quick-start)
- [How the Docker setup works](#how-the-docker-setup-works)
- [Day-to-day development](#day-to-day-development)
- [URLs](#urls)
- [Connecting to the databases](#connecting-to-the-databases)
- [Screenshots & stack case studies](#screenshots--stack-case-studies)
- [Demo accounts and coupons](#demo-accounts-and-coupons)
- [Configuration](#configuration)
- [Useful commands](#useful-commands)
- [Tests and quality checks](#tests-and-quality-checks)
- [Production](#production)
- [Troubleshooting](#troubleshooting)
- [Project layout](#project-layout)

## What is inside

| Area | What it does |
| --- | --- |
| **Identity** | JWT access tokens (15 min) with refresh-token rotation in an HTTP-only cookie. Detects reuse of a stolen refresh token and revokes every session. Redis blocklist, and instant revocation when roles change or an account is banned. |
| **Catalogue** | Categories and products in **MongoDB**: one document per product, with its SKU variants (price, attributes such as size or colour) embedded. Search uses Elasticsearch 8 behind a **circuit breaker**, with a MongoDB fallback. Semantic search and similar products use 1536-dimension vectors in an Elasticsearch HNSW (cosine) index. |
| **Cart** | Guest carts (HTTP-only cookie) and signed-in carts, merged at sign-in. Coupons, VAT, free-delivery threshold. |
| **Inventory** | Multi-warehouse stock with optimistic locking. Flash-sale reservations through an atomic Redis Lua script. |
| **Order** | Idempotent checkout (`Idempotency-Key` header), an order state machine and shipments per warehouse. |
| **Payment** | HMAC-signed webhooks for Stripe, bKash and SSLCommerz. Refunds, cash-on-delivery risk scoring and reconciliation of stuck payments. |
| **Analytics** | Star-schema data warehouse (`analytics_dw`) fed by an ETL worker. The executive dashboard reads only from it. |
| **Notification** | Domain events published to RabbitMQ and consumed by dedicated workers. |
| **Observability** | Request IDs, redacted JSON logs, Prometheus metrics, Sentry, and slow-query logging. |
| **Admin** | Catalogue, orders, refunds, users, roles and coupons, protected by Spatie RBAC. |

The code is split into layers, not modules:

| Layer | Folder | Holds |
| --- | --- | --- |
| Models | `app/Models` | Every Eloquent model, in one folder: PostgreSQL models and the MongoDB catalogue (`Product`, `Category`) |
| Domain | `app/Domain/<Area>` | Enums, business rules and exceptions (for example `OrderStatus`, `CodRiskScorer`, `ShopException`) |
| Application | `app/Application/<Area>` | Use cases that combine the domain and infrastructure (checkout, cart merge, pricing, search) |
| Infrastructure | `app/Infrastructure` | MongoDB, Elasticsearch, RabbitMQ, Redis scripts, circuit breaker, rate limiter, logging and metrics |
| Interface | `app/Http`, `app/Console` | Controllers, middleware and artisan commands |

Dependencies only point inwards. A test (`tests/Unit/ArchitectureTest.php`) fails if they don't. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#code-layout).

Three databases, each chosen for its job:

| Database | Engine | Holds |
| --- | --- | --- |
| `core_db` | PostgreSQL 15 | Users, roles, refresh tokens, carts, stock, orders, payments, coupons, idempotency keys. ACID transactions for checkout |
| `catalog_db` | MongoDB 8 | Categories, products with embedded variants, embeddings. Flexible attributes per product type, one read per product page |
| `analytics_dw` | PostgreSQL 15 | Star schema (`fact_sales`, `dim_*`) for reporting. The dashboard never touches `core_db` |

## Requirements

- Docker with Compose v2 (Docker Desktop, or Docker Engine on Linux)
- `make` (preinstalled on Linux and macOS; on Windows use WSL 2)
- About 6 GB of free RAM for the full stack (Elasticsearch and RabbitMQ are the heavy parts)
- Linux only: Elasticsearch needs a kernel setting. Run it once per boot, or add it to `/etc/sysctl.conf` to keep it:

  ```bash
  sudo sysctl -w vm.max_map_count=262144
  ```

## Quick start

```bash
cd ecommerce-platform
make up
```

Open <http://localhost:8080/store> and sign in as `customer@example.com` / `password`.

`make up` does everything on the first run:

1. Creates `.env` from `.env.example` and generates `APP_KEY` and `JWT_SECRET` (`make env`). An existing `.env` is never overwritten. Only empty keys are filled.
2. Builds the images from `Dockerfile` and starts the stack (`docker compose up -d --build --wait`).
3. Runs the `migrate` job: all three databases are migrated and the demo shop is seeded.
4. Fills the Elasticsearch search index.

Run `make up` again after you change the code. It rebuilds only what changed and leaves your data alone.

Stop with `make down` (keeps data). Start from scratch with `make reset` (deletes databases, search index and queues).

## How the Docker setup works

One `docker-compose.yml`, three groups of services:

| Group | Started by | Services |
| --- | --- | --- |
| **Full stack** (default) | `make up` / `docker compose up -d` | `nginx`, `app` (PHP-FPM), `queue`, `scheduler`, `es-worker`, `etl-worker`, `notification-worker`, the one-shot `migrate` job, `postgres`, `mongodb`, `redis`, `elasticsearch`, `rabbitmq` |
| **Dev** (profile `dev`) | `make dev` / `make vite` | `dev` (live code on PHP's built-in server), `vite` (hot reload) |
| **Observability** (profile `observability`) | `make up-obs` | Prometheus, Grafana, Alertmanager, Kibana, Fluent Bit, exporters (including MongoDB) |

Each environment uses the same file with its own `.env`:

| | Local | Production |
| --- | --- | --- |
| `.env` comes from | `.env.example` (`make env`) | `.env.production.example`, filled in by you |
| Images | Built from `Dockerfile` | Pulled from the registry (`APP_IMAGE`, `WEB_IMAGE`) |
| Passwords | Defaults (`secret`, `guest`, no Redis password) | Required. The containers refuse to start with defaults |
| Demo data | Seeded | Never. Only roles are created |
| Port | `8080` | `APP_PORT`, for example `80` |

Images: `Dockerfile` has two targets. `app` is PHP-FPM, also used by the workers, scheduler and `migrate`. `web` is Nginx with the compiled storefront baked in. The full stack runs the same images as production, so the source is **not** mounted into them. The `dev` profile is the one that mounts your code.

Ports: only the shop (`APP_PORT`, `DEV_PORT`, `5173`) is open to the network. PostgreSQL, MongoDB, Redis, Elasticsearch, RabbitMQ and the monitoring tools are published on `127.0.0.1` only. You can reach them from your machine, for example with a database client, but nobody else can.

Start-up order: `postgres`, `mongodb` and `redis` are healthy → `migrate` runs and exits → `app` and the workers start → `nginx` starts once `app` is healthy.

## Day-to-day development

For live code changes and hot reload, use the `dev` profile next to (or instead of) the full stack:

```bash
make dev     # http://localhost:8000/store: PHP changes show up on refresh
make vite    # http://localhost:5173: Vue and CSS changes show up instantly
```

`make dev` builds the dev PHP image (PHP 8.4 CLI + Composer). It runs `composer install` and builds the frontend if needed, then migrates and seeds. It uses the same PostgreSQL, MongoDB and Redis as the full stack. Jobs run inline and RabbitMQ publishing is off. Search uses Elasticsearch when the full stack is running, and the MongoDB fallback when it is not.

The dev containers run as your user, so the files they create (`vendor/`, `public/build`, `storage/`) stay yours.

Stop the Vite server with `docker compose stop vite`. The pages then use the built assets again (`make assets` rebuilds them).

Run PHP or Composer commands without installing anything:

```bash
make artisan c="route:list"
make composer c="require vendor/package"
make dev-shell                      # a shell in the dev container
```

## URLs

### Application

| Page | Full stack | Dev profile |
| --- | --- | --- |
| Storefront | <http://localhost:8080/store> | <http://localhost:8000/store> |
| Admin dashboard | <http://localhost:8080/admin> | <http://localhost:8000/admin> |
| API base | <http://localhost:8080/api/v1> | <http://localhost:8000/api/v1> |
| Liveness probe | <http://localhost:8080/up> | <http://localhost:8000/up> |
| Readiness probe (databases, cache, Redis) | <http://localhost:8080/health/ready> | <http://localhost:8000/health/ready> |
| Prometheus metrics | <http://localhost:8080/metrics> | <http://localhost:8000/metrics> |
| Vite dev server (hot reload) | | <http://localhost:5173> |

`/` redirects to `/store`. `/metrics` answers only from private networks, plus a bearer token if `METRICS_BEARER_TOKEN` is set.

### Storefront pages

| Path | Page |
| --- | --- |
| `/store` | Home |
| `/store/c/{slug}` | Category |
| `/store/search?q=...` | Search results |
| `/store/deals` | Flash deals |
| `/store/p/{slug}` | Product |
| `/store/cart` | Cart |
| `/store/checkout` | Checkout (sign-in needed) |
| `/store/orders`, `/store/orders/{orderNumber}` | Order history and detail (sign-in needed) |
| `/store/login`, `/store/register` | Sign in, create account |
| `/admin` | Analytics dashboard (staff roles only) |

### API endpoints (`/api/v1`)

Full request and response reference: [docs/API.md](docs/API.md).

| Group | Endpoints |
| --- | --- |
| Auth | `POST auth/register`, `POST auth/login`, `POST auth/refresh`, `POST auth/logout`, `POST auth/logout-all`, `GET auth/me` |
| Catalogue | `GET catalog/home`, `GET catalog/categories`, `GET catalog/products`, `GET catalog/products/{slug}`, `GET catalog/products/{slug}/related`, `GET catalog/products/{slug}/similar`, `POST catalog/semantic-search` |
| Inventory | `GET inventory/variants/{id}`, `POST flash-sales/variants/{id}/reserve` |
| Cart | `GET cart`, `POST cart/items`, `POST cart/coupon` (and matching update/remove routes) |
| Orders | `POST checkout` (send an `Idempotency-Key` header), `GET orders`, `GET orders/{orderNumber}` |
| Admin | `admin/catalog/*`, `admin/orders/*`, `admin/analytics/dashboard`, `admin/users/*`, `admin/coupons` (by role) |
| Webhooks | `POST payments/webhooks/{stripe\|bkash\|sslcommerz}` |

Quick check:

```bash
curl http://localhost:8080/api/v1/catalog/categories
curl -X POST http://localhost:8080/api/v1/auth/login \
     -H 'Content-Type: application/json' \
     -d '{"email":"customer@example.com","password":"password"}'
```

### Services

| Service | Address (this machine only) | Sign-in |
| --- | --- | --- |
| PostgreSQL | `127.0.0.1:5432` (`core_db`, `analytics_dw`) | `postgres` / `secret` |
| MongoDB | `mongodb://127.0.0.1:27017` (`catalog_db`, auth source `admin`) | `catalog` / `secret` |
| Redis | `127.0.0.1:6379` | none |
| Elasticsearch | <http://127.0.0.1:9200> | none (security off locally) |
| RabbitMQ (AMQP) | `127.0.0.1:5672` | `guest` / `guest` |
| RabbitMQ management | <http://127.0.0.1:15672> | `guest` / `guest` |
| RabbitMQ metrics | <http://127.0.0.1:15692/metrics> | none |
| Grafana | <http://127.0.0.1:3001> | `admin` / `admin123` |
| Prometheus | <http://127.0.0.1:9090> | none |
| Alertmanager | <http://127.0.0.1:9093> | none |
| Kibana | <http://127.0.0.1:5601> | none |

The last four start only with `make up-obs`. These credentials are local defaults. Production values come from its `.env`.

Every host port can be changed in `.env`: `APP_PORT`, `DEV_PORT`, `FORWARD_DB_PORT`, `FORWARD_MONGODB_PORT`, `FORWARD_REDIS_PORT`, `FORWARD_ES_PORT`, `FORWARD_RABBITMQ_PORT`, `FORWARD_RABBITMQ_MGMT_PORT`, `FORWARD_RABBITMQ_PROM_PORT`, `FORWARD_GRAFANA_PORT`, `FORWARD_PROMETHEUS_PORT`, `FORWARD_ALERTMANAGER_PORT`, `FORWARD_KIBANA_PORT`. `FORWARD_BIND` (default `127.0.0.1`) sets the address the services listen on.

## Connecting to the databases

All databases listen on `127.0.0.1` (`FORWARD_BIND`) so you can connect from PhpStorm, DataGrip, DBeaver, pgAdmin, MongoDB Compass, Redis Insight, or the terminal.

### Local credentials and connection strings

| Database | Host & port | Database / auth | User | Password | Connection URI / JDBC URL |
| --- | --- | --- | --- | --- | --- |
| **PostgreSQL (core)** | `127.0.0.1:5432` | `core_db` | `postgres` | `secret` | `postgresql://postgres:secret@127.0.0.1:5432/core_db` · `jdbc:postgresql://127.0.0.1:5432/core_db` |
| **PostgreSQL (analytics)** | `127.0.0.1:5432` | `analytics_dw` | `postgres` | `secret` | `postgresql://postgres:secret@127.0.0.1:5432/analytics_dw` · `jdbc:postgresql://127.0.0.1:5432/analytics_dw` |
| **MongoDB (catalogue)** | `127.0.0.1:27017` | `catalog_db` (authSource: `admin`) | `catalog` | `secret` | `mongodb://catalog:secret@127.0.0.1:27017/catalog_db?authSource=admin` |
| **Redis** | `127.0.0.1:6379` | DB `0` | *(none)* | *(empty locally)* | `redis://127.0.0.1:6379/0` |
| **Elasticsearch** | `127.0.0.1:9200` | HTTP API | *(none)* | *(security off locally)* | `http://127.0.0.1:9200` |
| **RabbitMQ (AMQP)** | `127.0.0.1:5672` | vhost `/` | `guest` | `guest` | `amqp://guest:guest@127.0.0.1:5672/` |

> These are the local `.env.example` defaults (`APP_ENV=local`). Check `.env` if you have customised `DB_PASSWORD`, `MONGODB_PASSWORD`, `REDIS_PASSWORD`, or `FORWARD_*` ports. Production requires unique passwords and never accepts defaults.

### Connect via CLI (no local clients needed)

```bash
# PostgreSQL: transactional database (core_db) and star-schema warehouse (analytics_dw)
docker compose exec postgres psql -U postgres -d core_db
docker compose exec postgres psql -U postgres -d analytics_dw

# MongoDB: product catalogue (catalog_db)
docker compose exec mongodb mongosh --username catalog --password secret --authenticationDatabase admin catalog_db

# Redis
docker compose exec redis redis-cli
```

### Connect in PhpStorm / DataGrip

1. Open **Database** tool window → **`+`** → **Data Source**.
2. Choose **PostgreSQL** (`127.0.0.1:5432`, add `core_db` and `analytics_dw` as separate data sources or enable both databases under *Schemas*), **MongoDB** (`127.0.0.1:27017`, database `catalog_db`, *Authentication database* `admin`), or **Redis** (`127.0.0.1:6379`, leave user and password empty).
3. Enter the credentials above and click **Test Connection**.

---

## Screenshots & stack case studies

All screenshots below were captured from the live Docker stack (`make up-obs` / `docker compose --profile observability up -d --wait`) running seeded demo data (`110` products across `44` categories in MongoDB, `544` inventory records across `4` warehouses in PostgreSQL, `110` indexed products and structured JSON logs in Elasticsearch, `9/9` Prometheus scrape targets UP, and `10/10` alert rules healthy).

### Quick jump

- [1. Storefront home (Vue 3, Tailwind 4, Nginx)](#1-storefront-home-vue-3-tailwind-4-nginx)
- [2. Search & circuit-breaker fallback (Elasticsearch 8 + MongoDB 8)](#2-search--circuit-breaker-fallback-elasticsearch-8--mongodb-8)
- [3. Product detail & polyglot data merge (MongoDB + PostgreSQL + Redis Lua)](#3-product-detail--polyglot-data-merge-mongodb--postgresql--redis-lua)
- [4. Checkout, payments & order state machine](#4-checkout-payments--order-state-machine)
- [5. Admin panel & star-schema analytics (`analytics_dw`)](#5-admin-panel--star-schema-analytics-analytics_dw)
- [6. Event-driven messaging & dead-letter queues (RabbitMQ 3.13)](#6-event-driven-messaging--dead-letter-queues-rabbitmq-313)
- [7. Centralised JSON logs & catalogue inspection (Fluent Bit + Elasticsearch + Kibana)](#7-centralised-json-logs--catalogue-inspection-fluent-bit--elasticsearch--kibana)
- [8. Dashboards & full-stack telemetry (Grafana 11)](#8-dashboards--full-stack-telemetry-grafana-11)
- [9. Metrics scraping & alert rules (Prometheus)](#9-metrics-scraping--alert-rules-prometheus)
- [10. Alert routing & silencing (Alertmanager)](#10-alert-routing--silencing-alertmanager)
- [11. Health probes, rate limiting & security guard rails](#11-health-probes-rate-limiting--security-guard-rails)

### 1. Storefront home (Vue 3, Tailwind 4, Nginx)

![haat. storefront home page showing departments, flash deals, search bar and cart badge](docs/screenshots/store-home.png)

- **Stack:** Vue 3 SPA (`resources/js/ecommerce/`), Pinia stores, Vue Router, Tailwind CSS 4, Vite 8, served by Nginx (`web` target image) with year-long immutable caching for `/build/*`.
- **Case study — edge + application shielding:** Every request passes through Nginx coarse per-IP limits (`60 req/s` general, `10 req/min` auth, `15 req/min` checkout) before reaching PHP-FPM (`app` image) and Laravel's Redis-backed token bucket middleware (`config/rate_limiter.php`). Guest carts use HTTP-only cookies and merge seamlessly into the authenticated user's cart on sign-in.

### 2. Search & circuit-breaker fallback (Elasticsearch 8 + MongoDB 8)

![Storefront search results for rice showing 23 matching products, price range and brand facets](docs/screenshots/store-search.png)

- **Stack:** Elasticsearch 8.15.3 (`ecommerce_products` index with `standard` analyser and 1536-dim cosine HNSW `dense_vector` embeddings), `CircuitBreaker('elasticsearch')` backed by Redis, and MongoDB 8 aggregation fallback.
- **Case study — zero-downtime search degradation:**
  - When Elasticsearch is healthy, `ProductSearchService` executes a boosted `multi_match` query (`name^3`, `brand^2`, `skus^4`, `description`, `category_name`) with `fuzziness: "AUTO"`, returning `engine: "elasticsearch"` (e.g. searching `"rice"` returns `23` products led by **Miniket Rice**).
  - If Elasticsearch fails `3` times within `60s`, the sliding-window circuit breaker (`app/Infrastructure/Resilience/CircuitBreaker/CircuitBreaker.php`) opens for `30s`. Requests immediately fall back to a MongoDB aggregation pipeline with identical filters, sorting (including active PostgreSQL flash-sale prices), and brand facets (`engine: "mongodb"`), then send a single half-open probe to recover automatically.
  - Every API response declares which engine served it:

  ```json
  {
    "engine": "elasticsearch",
    "data": [
      {
        "id": 42,
        "name": "Miniket Rice",
        "brand": "Meghna Mills",
        "price": 390,
        "compare_at_price": 420,
        "discount_percent": 7,
        "variants": [
          { "id": 52, "sku": "MEGH-42-1", "title": "5 kg", "price": 390, "available_stock": 76 },
          { "id": 53, "sku": "MEGH-42-2", "title": "10 kg", "price": 770 }
        ]
      }
    ]
  }
  ```

### 3. Product detail & polyglot data merge (MongoDB + PostgreSQL + Redis Lua)

![Miniket Rice product detail page displaying embedded 5 kg and 10 kg variants, stock indicator and pricing](docs/screenshots/store-product.png)

- **Stack:** MongoDB 8 (`products` collection with embedded `variants`), PostgreSQL 15 (`inventory_items`, `warehouses`), Redis 7 Lua script (`reserve_flash_sale.lua`).
- **Case study — right database per concern:**
  - **One-read product page:** Each product document in MongoDB embeds all SKU variants (`5 kg`, `10 kg`, attributes, active flags) with integer sequence IDs (`counters` collection) instead of ObjectIds, so PostgreSQL, Elasticsearch, and `analytics_dw` share identical `bigint` keys.
  - **Cross-database pricing & stock merge:** Authoritative stock counts and active flash-sale prices live in PostgreSQL (`core_db`). `ProductPresenter` and `PricingService` batch-fetch both stores once per request (never N+1) and merge in PHP.
  - **Oversell-proof flash sales:** Reservations execute atomically inside Redis via `app/Infrastructure/Redis/Scripts/reserve_flash_sale.lua`, which guards against duplicate reservation keys (`-2`), checks stock (`0` when exhausted), decrements stock, and creates a TTL hold (`SETEX`) in a single indivisible command.

### 4. Checkout, payments & order state machine

- **Stack:** PostgreSQL 15 transactions (`core_db`), `Idempotency-Key` table, `CodRiskScorer`, multi-warehouse allocation, HMAC-SHA256 webhooks (Stripe, bKash, SSLCommerz), `OrderStatus` enum state machine.
- **Case study — safe retries and split fulfilment:**
  - **Idempotent checkout:** `POST /api/v1/checkout` requires an `Idempotency-Key` header. Retries replay the stored response without double-charging or deducting stock twice, while failed attempts release the key for a clean retry.
  - **Zero client trust:** Server ignores client-sent totals and recalculates pricing, VAT (`5%`), delivery fee (`80 BDT`, free at `2,000 BDT`), and coupon eligibility inside `DB::transaction()`.
  - **Multi-warehouse split & locking:** `InventoryService` allocates across active hubs by priority (`DHK-01` → `DHK-02` → `CTG-01` → `SYL-01`) with `SELECT ... FOR UPDATE` and optimistic `version` locking, creating one shipment per hub.
  - **COD risk scoring:** `CodRiskScorer` scores orders `0–100` (order > `25,000 BDT`, account < `24h`, `>= 2` recent cancelled/failed orders, missing phone) and blocks Cash on Delivery when score `>= 70`.
  - **Strict transitions:** `OrderStatus` enforces valid transitions only (`PENDING → CONFIRMED → PACKED → SHIPPED → DELIVERED`, plus cancellation/refund paths; terminal states `CANCELLED`, `FAILED`, `REFUNDED` accept none).

### 5. Admin panel & star-schema analytics (`analytics_dw`)

![Admin analytics dashboard showing net revenue, orders, average order value, cart conversion, daily revenue chart, best-selling products and warehouse performance](docs/screenshots/admin-dashboard.png)

- **Stack:** Vue 3 admin layout, Spatie RBAC (`Super Admin`, `Finance/Analytics Viewer`, etc.), PostgreSQL 15 star schema (`analytics_dw`), `etl-worker` consuming RabbitMQ events.
- **Case study — OLTP / OLAP isolation:**
  - `AnalyticsQueryService` queries **exclusively** the `analytics` connection (`analytics_dw`: `fact_sales`, `fact_cart_events`, `dim_dates`, `dim_products`, `dim_warehouses`, `dim_customers`). Heavy dashboard queries never place read locks or CPU load on `core_db`.
  - Live snapshot above (signed in as `admin@example.com`): **৳1,857** net revenue, **4** confirmed orders, **৳464.25** average order value, **71.43%** cart conversion, top SKUs (**Hilsa**, **Rui Fish**, **Farm Eggs**, **Chinigura Aromatic Rice**), and fulfilment hub breakdown (**Dhaka Tejgaon Hub**).
  - The ETL loader (`AnalyticsEtlService`) is idempotent: replaying an `order.placed` event never double-counts revenue. Run `ecommerce:analytics-backfill` to backfill historical orders.

### 6. Event-driven messaging & dead-letter queues (RabbitMQ 3.13)

![RabbitMQ Management UI showing three durable application queues and their matching dead-letter queues](docs/screenshots/rabbitmq-queues.png)

- **Stack:** RabbitMQ 3.13 with Management UI (`:15672`) and native Prometheus plugin (`:15692/metrics`), topic exchange `ecommerce.events`, dead-letter exchange `ecommerce.dlx`.
- **Case study — decoupled workers and poison-message isolation:**

| Consumer container | Queue | Routing keys | Dead-letter queue |
| --- | --- | --- | --- |
| `es-worker` | `catalog.sync.elasticsearch` | `catalog.product.*` | `catalog.sync.elasticsearch.dlq` |
| `etl-worker` | `analytics.etl.dw` | `order.placed`, `order.status_changed`, `payment.refunded`, `cart.created`, `cart.converted` | `analytics.etl.dw.dlq` |
| `notification-worker` | `notifications.dispatch` | `order.placed`, `order.status_changed`, `payment.failed` | `notifications.dispatch.dlq` |

- Checkout never waits for Elasticsearch indexing, warehouse ETL, or email/SMS dispatch. If RabbitMQ is disabled or temporarily unavailable, `RABBITMQ_LOCAL_DELIVERY=true` runs the same handlers in-process after commit. Poison messages route to `*.dlq`, immediately triggering the `RabbitMqDeadLetterNonEmpty` alert.

### 7. Centralised JSON logs & catalogue inspection (Fluent Bit + Elasticsearch + Kibana)

![Kibana dashboard showing Laravel JSON logs and all 110 indexed Elasticsearch products side by side](docs/screenshots/kibana-dashboard.png)

![Kibana Discover displaying structured JSON logs with timestamp, request_id, order_number and worker context](docs/screenshots/kibana-discover.png)

- **Stack:** Laravel `json_file` Monolog channel + `RedactSensitiveDataProcessor` → Fluent Bit 3.1 → Elasticsearch 8 (`logs-laravel-*` data stream + `ecommerce_products`) → Kibana 8.15.3.
- **Case study — secret-safe tracing across HTTP and workers:**
  - `AssignRequestId` attaches an `X-Request-ID` header and Monolog context to every request and propagates it into RabbitMQ payloads, so a single `request_id` (e.g. `404e4002-3de8-4b50-b4b0-0aba1a0841cf` above) traces an order (`ORD-20261229-W2HUJG`) from checkout to `NotificationWorker`.
  - `RedactSensitiveDataProcessor` recursively masks passwords, JWTs, refresh tokens, cookies, card numbers, CVVs, and `Bearer ...` strings before logs hit disk.
  - A priority-`200` index template (`docker/observability/elasticsearch/logs-laravel-template.json`) sets `number_of_replicas: 0` on single-node local clusters so Elasticsearch health stays **`green`** (`100%` active shards). Re-run `./docker/observability/setup-observability.sh` after `make reset` to restore the template and Kibana data views/dashboard.

### 8. Dashboards & full-stack telemetry (Grafana 11)

**E-Commerce Modular Monolith Overview** — service health bar (App, PostgreSQL, MongoDB, Redis, Elasticsearch `GREEN`, RabbitMQ, orders placed, stuck pending orders), API p95/p99 latency, HTTP status rate, checkout funnel, RabbitMQ queue depth, Redis memory & hit ratio (split into dedicated panels), and PostgreSQL connections & locks:

![Grafana E-Commerce overview dashboard showing green health stats, API latency, request rates and database metrics](docs/screenshots/grafana-overview.png)

**Infrastructure & Backing Services** — deep dive across Elasticsearch (`32` active shards, `0` unassigned, `110` indexed products, `9` log docs, JVM heap sawtooth, indexing/search rates), PostgreSQL (`core_db`/`analytics_dw` connections, commits/rollbacks, cache hit ratio), MongoDB (connections, opcounters/sec, WiredTiger cache), Redis, RabbitMQ, Nginx, and PHP-FPM:

![Grafana Infrastructure and Backing Services dashboard displaying Elasticsearch, PostgreSQL, MongoDB, Redis and RabbitMQ panels](docs/screenshots/grafana-infrastructure.png)

**Logs, Search Index & Alerts** — unified single pane combining Prometheus scrape target status (`9` UP, `0` DOWN), active alerts, Elasticsearch log volume by severity, live Laravel JSON log stream, and the indexed product catalogue table:

![Grafana Logs, Search Index and Alerts dashboard combining Prometheus status, active alerts, Elasticsearch logs and product index table](docs/screenshots/grafana-logs-alerts.png)

- **Provisioned datasources:** `Prometheus` (`prometheus`), `Alertmanager` (`alertmanager`), `Elasticsearch Logs` (`elasticsearch-logs`), and `Elasticsearch Products` (`elasticsearch-products`), all loaded automatically from `docker/observability/grafana/provisioning/`.

### 9. Metrics scraping & alert rules (Prometheus)

![Prometheus Targets page showing all scrape jobs healthy and up with zero errors](docs/screenshots/prometheus-targets.png)

![Prometheus Alerts page listing all 10 ecommerce_critical_alerts rules inactive and healthy](docs/screenshots/prometheus-alerts.png)

- **9 scrape targets (all UP):** `laravel-app` (`nginx:80/metrics`), `nginx` (`nginx-exporter:9113`), `php-fpm` (`php-fpm-exporter:9253`), `postgres` (`postgres-exporter:9187`), `mongodb` (`mongodb-exporter:9216`), `redis` (`redis-exporter:9121`), `elasticsearch` (`elasticsearch-exporter:9114`), `rabbitmq` (`rabbitmq:15692`), and `prometheus` (`localhost:9090`).
- **10 alert rules (`docker/observability/prometheus/alert_rules.yml`):**

| Alert | Severity | Condition | For |
| --- | --- | --- | --- |
| `CheckoutHighErrorRate` | `critical` | Checkout 5xx ratio `> 2%` | `2m` |
| `RabbitMqQueueBacklog` | `warning` | `rabbitmq_queue_depth > 500` | `2m` |
| `RabbitMqDeadLetterNonEmpty` | `critical` | `rabbitmq_queue_depth{queue=~".*\\.dlq$"} > 0` | `1m` |
| `StuckPendingOrders` | `warning` | `ecommerce_stuck_pending_orders > 0` | `5m` |
| `RedisHighMemoryUsage` | `critical` | Redis memory `> 85%` of max | `2m` |
| `AuthBlocklistSpike` | `warning` | Rejected/revoked JWT rate `> 5/s` | `1m` |
| `MongoDbDown` | `critical` | `mongodb_up == 0` | `1m` |
| `ElasticsearchDown` | `critical` | `elasticsearch_clusterinfo_up == 0` | `1m` |
| `ElasticsearchClusterRed` | `critical` | `elasticsearch_cluster_health_status{color="red"} == 1` | `2m` |
| `ScrapeTargetDown` | `warning` | `up == 0` | `2m` |

### 10. Alert routing & silencing (Alertmanager)

![Alertmanager UI showing a healthy cluster ready to group, silence and route alerts](docs/screenshots/alertmanager.png)

- **Configuration:** `docker/observability/alertmanager/alertmanager.yml` groups alerts by `alertname` and `severity`, routing `critical` alerts to `critical-alerts` (`repeat_interval: 1h`) and all others to `default-local` (`repeat_interval: 4h`).
- **Local vs production:** The local config omits external webhooks so Alertmanager displays firing/silenced alerts cleanly at `:9093` and in Grafana without failing on an unreachable relay. Uncomment the Slack or webhook receiver blocks when wiring production notifications.

### 11. Health probes, rate limiting & security guard rails

- **Live readiness probe (`GET /health/ready`)** checks all three databases, cache, and Redis:

  ```json
  {
    "status": "ok",
    "checks": {
      "database_core": { "status": "ok", "latency_ms": 9.66 },
      "database_catalog": { "status": "ok", "latency_ms": 0.72 },
      "database_analytics": { "status": "ok", "latency_ms": 9.69 },
      "cache": { "status": "ok", "latency_ms": 1.32 },
      "redis": { "status": "ok", "latency_ms": 0.2 }
    }
  }
  ```

- **Token bucket presets (`config/rate_limiter.php`):** `api` (`120/min`), `auth_login` (`10/min`), `auth_refresh` (`30/min`), `search` (`30/min`), `cart_write` (`60/min`), `checkout` (`10/min`), `flash_sale` (`5/min`), `payments` (`20/min`), and `webhooks` (`300` burst, `10/s`), with `fail_open=true` if Redis blips.
- **Auth & hardening:** 15-minute JWT access tokens, rotating HTTP-only `SameSite=Strict` refresh cookies with reuse detection, Redis blocklist + `token_version` instant revocation, HMAC-SHA256 webhooks that fail closed in production, redacted JSON logs, and strict architecture enforcement (`tests/Unit/ArchitectureTest.php`).

---

## Demo accounts and coupons

Local and testing only. All demo accounts use the password `password`. They are **never** created in production: the seeder only creates roles there.

| Role | Email | Can open |
| --- | --- | --- |
| Customer | `customer@example.com` | Storefront, checkout, orders |
| Super Admin | `admin@example.com` | Everything |
| Catalog Manager | `catalog@example.com` | Admin catalogue |
| Order/Warehouse Manager | `orders@example.com` | Admin orders, refunds |
| Finance/Analytics Viewer | `analyst@example.com` | Analytics dashboard |
| Support Agent | `support@example.com` | Admin orders |

Coupons: `WELCOME10`, `SAVE100`, `BIGBASKET15`, and `EID2025` (expired, to show the error).

## Configuration

All settings live in `.env` (local template: `.env.example`, production template: `.env.production.example`). `docker-compose.yml` reads it twice: as settings for the containers, and to fill in the `${...}` values in the compose file itself.

The compose file already points the app at the `postgres`, `mongodb`, `redis`, `elasticsearch` and `rabbitmq` containers, so you never set those hosts yourself. The settings you are most likely to change:

| Variable | Default | What it does |
| --- | --- | --- |
| `APP_ENV` | `local` | `production` turns on config caching, required secrets and roles-only seeding |
| `APP_URL` | `http://localhost:8000` | Public base URL |
| `APP_KEY`, `JWT_SECRET` | generated by `make env` | Encryption key and JWT signing secret. Never change them on a live system |
| `DB_USERNAME`, `DB_PASSWORD` | `postgres`, `secret` | PostgreSQL user. Applied when the database volume is first created |
| `MONGODB_USERNAME`, `MONGODB_PASSWORD` | `catalog`, `secret` | MongoDB root user, created when the volume is first created. Required (not `secret`) in production, unless `MONGODB_URI` is set |
| `MONGODB_URI` | empty | Full connection string (for example MongoDB Atlas); overrides the host settings |
| `MONGODB_CACHE_GB` | `0.25` | MongoDB WiredTiger cache. Raise it in production |
| `REDIS_PASSWORD` | empty | Required in production |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | `guest`, `guest` | Required (not `guest`) in production |
| `JWT_TTL` | `15` | Access token lifetime in minutes |
| `STRIPE_/BKASH_/SSLCOMMERZ_WEBHOOK_SECRET` | empty | Local placeholders are used when empty. In production a missing secret switches that webhook off |
| `ECOM_CURRENCY`, `ECOM_TAX_RATE`, `ECOM_SHIPPING_FLAT`, `ECOM_FREE_SHIPPING_THRESHOLD` | `BDT`, `0.05`, `80`, `2000` | Shop pricing |
| `METRICS_BEARER_TOKEN` | empty | Extra protection for `/metrics` |
| `SENTRY_LARAVEL_DSN`, `VITE_SENTRY_DSN` | empty | Error tracking for backend and frontend |
| `APP_IMAGE`, `WEB_IMAGE` | `ecommerce-platform-{app,web}:local` | Images to run. Production sets registry tags |
| `APP_REPLICAS`, `QUEUE_REPLICAS` | `1` | Number of PHP-FPM and queue containers |
| `ES_HEAP` | `512m` | Elasticsearch memory |
| `RESTART_POLICY` | `unless-stopped` | `always` in production |

After changing `.env`, apply it with `make up` (full stack) or `docker compose up -d dev` (dev profile).

Shop settings: `config/ecommerce.php`. Rate limit presets per route group: `config/rate_limiter.php`.

## Useful commands

Run `make help` for every target.

| Command | What it does |
| --- | --- |
| `make up` | Build and start the full stack, migrate, seed and index |
| `make up-obs` | Same, plus the monitoring stack |
| `make dev` / `make vite` | Live-code server on :8000 / hot reload on :5173 |
| `make down` / `make reset` | Stop everything (keep data / delete data) |
| `make ps` / `make logs` | Container status / tail app and worker logs |
| `make shell` / `make dev-shell` | Shell in the `app` / `dev` container |
| `make artisan c="..."` | Any artisan command, in the dev container |
| `make composer c="..."` | Any Composer command, in the dev container |
| `make assets` | Build the frontend into `public/build` |

Artisan commands of the shop. Run them in the full stack with `docker compose exec app php artisan ...`:

| Command | What it does |
| --- | --- |
| `ecommerce:migrate [--fresh] [--seed]` | Migrate all three databases: tables in PostgreSQL, collections and indexes in MongoDB (`--fresh` wipes them first) |
| `ecommerce:reindex-catalog` | Rebuild the Elasticsearch product index (keywords and vectors) from MongoDB |
| `ecommerce:create-admin you@example.org --role="Super Admin"` | Create or promote a staff account (use this in production) |
| `ecommerce:reconcile-payments` | Resolve stuck payments (scheduled every 15 min) |
| `ecommerce:prune-expired-tokens` | Delete expired refresh tokens (scheduled hourly) |
| `ecommerce:mark-abandoned-carts` | Mark abandoned carts (scheduled hourly) |

## Tests and quality checks

All of them run in containers:

```bash
make ci        # everything below except e2e
make test      # PHPUnit: SQLite in memory for PostgreSQL, a throwaway MongoDB database (starts mongodb)
make lint      # Pint code style check (make fix to fix)
make analyse   # Larastan level 5
make test-js   # Vitest frontend unit tests
```

End-to-end tests (Playwright) run against a running shop:

```bash
make up
docker run --rm --network host -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app \
  -e E2E_BASE_URL=http://localhost:8080 \
  mcr.microsoft.com/playwright:v1.66.1-noble sh -c "npm ci && npx playwright test"
```

Keep the image tag in step with `@playwright/test` in `package-lock.json` (now 1.66.1).

CI (`.github/workflows/ecommerce-platform.yml` at the repo root) runs Pint, Larastan, `composer audit`, `npm audit`, PHPUnit on PHP 8.3 and 8.4, Vitest and the production build. It then builds both Docker images and pushes them to GHCR on `main`.

Larastan runs at level 5. Errors inherited from the original code are recorded in `phpstan-baseline.neon`, so CI fails on any **new** error. Shrink the baseline over time.

## Production

The same `docker-compose.yml`, with a production `.env`:

```bash
cp .env.production.example .env && chmod 600 .env
# Fill in every empty value: APP_KEY, JWT_SECRET, passwords, webhook secrets,
# APP_URL, and APP_IMAGE / WEB_IMAGE (the sha- tags CI pushed)
make deploy                                    # docker compose pull && up -d --no-build --wait
docker compose exec app php artisan ecommerce:create-admin you@example.org
docker compose exec app php artisan ecommerce:reindex-catalog
```

What protects production:

- The containers **refuse to start** with `APP_ENV=production` if `APP_KEY` or `JWT_SECRET` is empty, or if the PostgreSQL, MongoDB, Redis or RabbitMQ password is missing or still a local default.
- Demo accounts are never seeded. A gateway with no webhook secret has its webhook switched off.
- Only Nginx is published to the network. The backing services listen on `127.0.0.1`.
- Every routine deploy runs `migrate` first, and the app waits for it.

To build the images yourself instead of pulling them: `make images`.

Read **[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)** before the first deploy. It covers secrets, TLS and load balancers, the first Super Admin, scaling, backups, rollback and incident checks.

## Troubleshooting

| Problem | Fix |
| --- | --- |
| Elasticsearch exits straight away (Linux) | `sudo sysctl -w vm.max_map_count=262144`, then `make up` |
| `make up` stops with "container ... is unhealthy" | `make ps`, then `docker compose logs <service>` |
| `migrate` failed | `docker compose logs migrate`. Fix the cause, then `make up` again |
| Port already in use | Set another port in `.env`, for example `APP_PORT=8081`, `DEV_PORT=8001` or `FORWARD_DB_PORT=5433` |
| Code change not visible on :8080 | The full stack runs built images. Run `make up`, or work on :8000 with `make dev` |
| Blank page or `Vite manifest not found` on :8000 | `make assets` |
| Pages on :8000 load nothing after Vite stopped | Delete `public/hot` (left over from a killed Vite server) |
| Search returns nothing | `docker compose exec app php artisan ecommerce:reindex-catalog` |
| Changed `DB_PASSWORD` and PostgreSQL rejects it | The password is set when the volume is created. `make reset` (deletes data), or change it inside PostgreSQL |
| Changed `MONGODB_PASSWORD` and MongoDB rejects it | Same: set when the `mongodb_data` volume is created. `make reset`, or change it with `mongosh` |
| `/health/ready` reports `database_catalog: fail` | MongoDB is down or the credentials are wrong: `docker compose logs mongodb` |
| `APP_KEY is not set` / `set a real DB_PASSWORD` | `APP_ENV=production` needs real secrets. Locally, set `APP_ENV=local` and run `make env` |
| Files in `vendor/` or `storage/` owned by root | They were created by an older setup. `sudo chown -R $(id -u):$(id -g) vendor storage bootstrap/cache public/build` |

## Project layout

```text
app/Models/              Every Eloquent model (PostgreSQL and the MongoDB catalogue)
app/Domain/<Area>/       Enums, business rules, exceptions
app/Application/<Area>/  Use cases: checkout, cart merge, pricing, search, ETL, auth
app/Infrastructure/      MongoDB, Elasticsearch, RabbitMQ, Redis scripts, circuit breaker, rate limiter, logging, metrics
app/Http/                Controllers (one folder per area), middleware, cookie helpers
app/Console/Commands/    Artisan commands (migrate, reindex, reconcile, prune)
config/ecommerce.php     Shop settings (pricing, payments, auth, search)
config/rate_limiter.php  Rate limit presets per route group
database/migrations/     core_db; catalog/ (MongoDB collections and indexes) and analytics/ (analytics_dw)
resources/js/ecommerce/  Vue 3 storefront + admin (Pinia, Vue Router, Tailwind 4)
docker-compose.yml       The one Compose file: full stack, dev and observability profiles
Dockerfile               Production images: app (PHP-FPM) and web (Nginx)
docker/                  Dev PHP image, entrypoint, .env helper, Nginx template, PHP/FPM config, PostgreSQL init, observability
e2e/                     Playwright end-to-end tests
docs/                    Architecture, API, deployment runbook
```
