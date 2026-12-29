# Architecture

## Shape: one application in domain layers

One Laravel application, one deployable image. The code is split by **layer**, and inside each layer by business **area** (Catalog, Cart, Identity, Inventory, Order, Payment, Analytics, Notification). Areas talk to each other through application services, and through domain events on RabbitMQ for work that can happen later.

```mermaid
flowchart LR
    Browser["Browser<br/>Vue 3 SPA (/store, /admin)"]
    LB["Load balancer / TLS"]
    Nginx["Nginx (web image)<br/>static assets, edge rate limits"]
    FPM["PHP-FPM (app image)<br/>/api/v1"]
    Q["Queue workers<br/>(Redis)"]
    S["Scheduler"]
    C1["es-worker"]
    C2["etl-worker"]
    C3["notification-worker"]
    PG[("PostgreSQL 15<br/>core_db · analytics_dw")]
    MG[("MongoDB 8<br/>catalog_db")]
    R[("Redis 7")]
    ES[("Elasticsearch 8<br/>keywords + kNN vectors")]
    MQ[("RabbitMQ 3.13")]

    Browser --> LB --> Nginx --> FPM
    FPM --> PG
    FPM --> MG
    FPM --> R
    FPM -- "circuit breaker" --> ES
    FPM -- "domain events" --> MQ
    MQ --> C1 --> ES
    C1 --> MG
    MQ --> C2 --> PG
    MQ --> C3
    Q --> PG
    S --> PG
```

## Code layout

```text
app/
├── Models/                   every Eloquent model in one folder (catalogue on MongoDB,
│                             the rest on PostgreSQL), Laravel's default place
├── Domain/<Area>/            the business: no HTTP, no queues, no search engines
│   ├── Enums/                value sets and state (OrderStatus)
│   ├── Services/             pure business rules (CodRiskScorer)
│   └── Exceptions/           ShopException (Shared)
├── Application/<Area>/       use cases: CheckoutService, CartMergeService, PricingService,
│                             ProductSearchService, JwtAuthService, AnalyticsEtlService ...
├── Infrastructure/
│   ├── Persistence/MongoDB/  typed MongoDB access, integer id sequences
│   ├── Search/               Elasticsearch index sync, keyword and kNN search
│   ├── Messaging/            RabbitMQ publisher (topic exchange, dead-letter queues)
│   ├── Redis/Scripts/        Lua scripts (atomic flash-sale reservation)
│   ├── Resilience/           CircuitBreaker, TokenBucketRateLimiter
│   └── Observability/        JSON log tap, redaction, Prometheus metrics
├── Http/
│   ├── Controllers/<Area>/   thin: validate input, call an application service, return JSON
│   ├── Middleware/           request id, JWT blocklist, security headers, token bucket
│   └── Support/              HTTP helpers (guest cart cookie)
├── Console/Commands/         artisan commands (migrate, reindex, reconcile, prune, consume)
└── Providers/                service providers
```

**Dependency rule:** Http and Console → Application → Domain → Models. Application may use Infrastructure; Infrastructure never uses Application or Http. Models know their database connection, so the only part of Infrastructure that Models and Domain may use is `Persistence`. `tests/Unit/ArchitectureTest.php` enforces this.

Routes are wired in `routes/api.php` (served under `/api/v1`) and `routes/web.php`. Middleware is registered in `bootstrap/app.php`.

## Data: three databases, two engines

| Database | Engine | Owner areas | Why this engine |
| --- | --- | --- | --- |
| `core_db` | PostgreSQL 15 | Identity, Cart, Inventory, Order, Payment, RBAC | Transactional data. Checkout needs ACID across stock, orders and payments, row locks and foreign keys. |
| `catalog_db` | MongoDB 8 | Catalog | Read-heavy, flexible attributes per product type. One document per product with its variants embedded, so a product page is one read and a product with all its SKUs is one atomic write. |
| `analytics_dw` | PostgreSQL 15 | Analytics | Star schema (`fact_sales`, `fact_cart_events`, `dim_*`). Reporting queries never touch the shop's tables. |

### The product document

```json
{
  "_id": 42,
  "name": "Miniket Rice", "slug": "miniket-rice", "brand": "Meghna Mills",
  "description": "...", "status": "active", "is_featured": true,
  "category_id": 14, "metadata": { "icon": "pot" },
  "min_price": 390.0,
  "variants": [
    { "id": 52, "sku": "MEGH-42-1", "title": "5 kg", "price": 390.0,
      "compare_at_price": 420.0, "attributes": { "size": "5 kg" },
      "weight_grams": 0, "is_active": true }
  ]
}
```

- **Integer ids.** Products, variants and categories get integer ids from an atomic counter (`counters` collection, `findOneAndUpdate` + `$inc`), not ObjectIds. `cart_items`, `inventory_items` and `order_items` in PostgreSQL keep plain `bigint` references, and Elasticsearch and `analytics_dw` use the same numbers. A variant saved again with the same SKU keeps its id.
- **Indexes:** unique `slug`, unique `variants.sku` and `variants.id` (multikey), plus compound indexes for status + category, brand, price and featured order. See `database/migrations/catalog`.
- **Denormalised `min_price`:** the cheapest active variant, kept on save, so the MongoDB fallback can sort by price.
- **Embeddings** (1536 floats) live in their own collection, `product_embeddings`, so listing queries never load them.
- **Cross-database rules:** prices come from MongoDB, stock and flash-sale prices from PostgreSQL. They are combined in PHP (`ProductPresenter`, `PricingService`), one query per database per request, never per product.

### Search and vectors

Elasticsearch 8 holds a copy of each active product: keywords, facets and the embedding as a `dense_vector` (HNSW graph, cosine similarity). The `es-worker` updates it from RabbitMQ events; `ecommerce:reindex-catalog` rebuilds it from MongoDB.

| Query | Elasticsearch up | Elasticsearch down (circuit breaker open) |
| --- | --- | --- |
| Listing, search, facets | `multi_match` with fuzziness, filters, sort | MongoDB aggregation: regex terms, the same filters and sorts, `$group` facets |
| Similar products, semantic search | kNN on the HNSW index | Exact cosine over at most `CATALOG_VECTOR_FALLBACK_SCAN_LIMIT` stored vectors (default 5000) |

Every response says which engine answered (`engine`: `elasticsearch` or `mongodb`).

### Why analytics stays on PostgreSQL

At this size a PostgreSQL star schema answers every dashboard query in milliseconds, uses no extra RAM, and the ETL worker writes to it with the same tools as the rest of the shop. Move `analytics_dw` to a columnar store (ClickHouse) when `fact_sales` reaches hundreds of millions of rows or reports start scanning years of data: only `AnalyticsEtlService` and `AnalyticsQueryService` change.

Migrations live in `database/migrations` (core_db), `database/migrations/catalog` (MongoDB collections and indexes) and `database/migrations/analytics`. `php artisan ecommerce:migrate` runs all three.

## Request path

1. **Nginx** serves `/build/*` with year-long caching. It applies coarse per-IP limits (login 10/min, checkout 15/min, general 60/s) and passes PHP requests to FPM. The client IP is only taken from `X-Forwarded-For` when the request comes from `NGINX_TRUSTED_PROXIES`.
2. **Laravel middleware**, in order: request ID → trusted proxies → CORS → security headers → token bucket (`api` for all routes, plus a stricter bucket per route group) → JWT auth → JWT blocklist → Spatie role check.
3. **Controllers** validate input, call application services and return JSON. Expected business errors throw `ShopException` with an HTTP status. Anything else becomes a generic 500 and is reported to Sentry, so stack traces and SQL never reach clients.

## Resilience

| Concern | Mechanism |
| --- | --- |
| Elasticsearch outage | `CircuitBreaker('elasticsearch')`: after 3 failures in 60s it opens for 30s, then sends one half-open probe. Meanwhile search runs on MongoDB, and similar products on a bounded cosine scan. |
| Abuse and brute force | Two layers: Nginx `limit_req`, and Laravel `TokenBucketRateLimiter` (atomic Redis Lua script, per user or per IP). |
| Redis blip in the rate limiter | Fail-open (`RATE_LIMITER_FAIL_OPEN=true`), so shoppers are not locked out. |
| Duplicate checkout (double click, retry) | `Idempotency-Key` header, stored in `idempotency_keys` and replayed. |
| Overselling | Optimistic locking (`version` column) on inventory. Flash sales use an atomic Lua reservation with a TTL. |
| Stuck payments | `ecommerce:reconcile-payments` every 15 minutes. |
| Poison messages | Each RabbitMQ queue has a dead-letter queue. |
| MongoDB outage | `/health/ready` returns 503, so the load balancer stops sending traffic. The `MongoDbDown` alert fires. |
| Rolling restarts | FPM health via `/ping`. Nginx re-resolves `app` every 10s. Workers stop gracefully on SIGTERM (60s grace). |

## Security model

- **Tokens:** 15-minute JWT access tokens. Refresh tokens are rotated on every use and stored hashed; the cookie is HTTP-only, `Secure`, `SameSite=Strict` and scoped to `/api/v1/auth`. Reusing a rotated token revokes the whole family. A `token_version` claim allows instant revocation on a role change, ban or "log out everywhere".
- **Authorisation:** Spatie roles on the `api` guard: Super Admin, Catalog Manager, Order/Warehouse Manager, Finance/Analytics Viewer, Support Agent, Customer.
- **Webhooks:** HMAC-SHA256 checked with `hash_equals`. A missing secret rejects that gateway (fail closed). Placeholder secrets exist only in `local` and `testing`.
- **Passwords:** in production at least 10 characters, mixed case, a number, and not in known breaches. Demo accounts are never seeded in production.
- **Headers:** `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`, plus HSTS and a strict CSP in production (`config/security.php`).
- **Logs:** redacted JSON. Passwords, tokens, card data and authorisation headers are masked before they are written.
- **Production guard rails:** `DB::prohibitDestructiveCommands()` blocks `migrate:fresh` and `db:wipe`. Strict Eloquent mode is on outside production. The entrypoint refuses to start without `APP_KEY` or `JWT_SECRET`, or with a default PostgreSQL, MongoDB, Redis or RabbitMQ password.

## Background work

| Process | Command | Does |
| --- | --- | --- |
| `queue` | `queue:work redis` | Laravel jobs |
| `scheduler` | `schedule:work` | Payment reconciliation (15 min), pruning expired refresh tokens (hourly), marking abandoned carts (hourly), pruning failed jobs (daily) |
| `es-worker` | `rabbitmq:consume catalog-sync` | Keeps the Elasticsearch index (keywords and vectors) in step with MongoDB `catalog_db` |
| `etl-worker` | `rabbitmq:consume analytics-etl` | Loads orders and refunds into `analytics_dw` |
| `notification-worker` | `rabbitmq:consume notifications` | Emails, SMS and invoices |

## Observability

- **Logs:** `stderr_json` in containers (one redacted JSON object per line, with the request ID). The full local stack also writes `laravel-json.log`, which Fluent Bit ships to Elasticsearch for Kibana.
- **Metrics:** `/metrics` exposes HTTP requests, orders placed, flash-sale oversell attempts, cart merges, JWT blocklist hits, worker job failures, stuck pending orders and RabbitMQ queue depth. Prometheus scrapes it together with Nginx, PHP-FPM, PostgreSQL, MongoDB, Redis and RabbitMQ exporters. Alert rules are in `docker/observability/prometheus/alert_rules.yml`, and a Grafana dashboard is provisioned.
- **Errors and traces:** Sentry for PHP (`SENTRY_LARAVEL_DSN`) and Vue (`VITE_SENTRY_DSN`), with the release set to the image version.
- **Health:** `/up` (process alive) and `/health/ready` (PostgreSQL core_db and analytics_dw, MongoDB catalog_db, cache and Redis; returns 503 if any fails).
