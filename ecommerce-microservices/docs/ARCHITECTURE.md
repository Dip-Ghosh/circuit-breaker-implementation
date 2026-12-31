# Architecture (v2)

**haat.** (হাট, a village market) is a hyper-local grocery and electronics marketplace in the style of Chaldal and Amazon: one-hour delivery slots from four city hubs, flash sales that must never oversell, typo-tolerant instant search, and live order tracking.

v2 replaces the six-service v1 split with a polyglot platform. Each part uses the store that suits its job, every database belongs to exactly one service, and every failure has a planned answer. This document explains the shape and the reasoning. [CONTRACTS.md](CONTRACTS.md) is the binding specification for every API, event, header, error code and Redis key; where the two differ, the contract wins.

Contents: [1 System](#1-system-overview) · [2 Bounded contexts](#2-bounded-contexts) · [3 Data stores](#3-data-stores-one-owner-each) · [4 Communication](#4-communication) · [5 Key flows](#5-key-flows) · [6 Production bugs and edge cases](#6-production-bugs-and-edge-cases) · [7 Security](#7-security) · [8 Observability](#8-observability) · [9 Data platform](#9-data-platform) · [10 Deployment](#10-deployment) · [11 Testing](#11-testing) · [12 Development compromises](#12-development-compromises)

---

## 1. System overview

```mermaid
flowchart TB
    subgraph Clients
        B["Browser / mobile web<br/>Nuxt 3 storefront (SSR + hydration)"]
        PSP["Payment providers<br/>Stripe · bKash · SSLCommerz"]
    end

    subgraph Edge
        NGX["edge-proxy · Nginx<br/>TLS 1.2/1.3 · HSTS · slowloris guards"]
        GW["api-gateway · Express 5<br/>correlation id · IP bans · geo-block<br/>JWT + blocklist · token buckets · breakers"]
    end

    subgraph Services
        AUTH["auth-service<br/>Express 5"]
        CAT["catalog-service + catalog-worker<br/>Express 5 · GraphQL aggregator"]
        RT["realtime-service ×2<br/>Socket.io"]
        CO["cart-order-service<br/>Laravel 13"]
        INV["inventory-service<br/>Laravel 13"]
        PAY["payment-service<br/>Laravel 13"]
        NOTE["notification-service<br/>Laravel 13 workers"]
        WEB["storefront<br/>Nuxt 3 SSR"]
    end

    subgraph Stores["Data stores (one owner each)"]
        PGA[("PostgreSQL<br/>auth_db")]
        MDB[("MongoDB rs0<br/>catalog")]
        ES[("Elasticsearch<br/>products alias")]
        MY[("MySQL 8.4<br/>cart_order")]
        PGI[("PostgreSQL<br/>inventory_db")]
        PGP[("PostgreSQL<br/>payment_db")]
        CAS[("Cassandra<br/>notifications")]
        RD[("Redis<br/>prefix per owner")]
    end

    MQ{{"RabbitMQ<br/>ecommerce.events (topic)<br/>ecommerce.dlx · retry queues"}}

    subgraph Analytics["Data platform (profile: analytics)"]
        ING["lake-ingestor"]
        S3[("Object store<br/>bronze · silver · gold")]
        AF["Airflow 3.1 + PySpark 4.0"]
        AAPI["analytics-api<br/>FastAPI"]
        PGX[("PostgreSQL<br/>analytics_db")]
    end

    B -- "HTTPS + WebSocket" --> NGX
    PSP -- "signed webhooks" --> NGX
    NGX --> GW
    GW --> AUTH & CAT & RT & CO & INV & PAY & NOTE & WEB & AAPI

    AUTH --- PGA
    CAT --- MDB
    CAT --- ES
    CO --- MY
    INV --- PGI
    PAY --- PGP
    NOTE --- CAS
    GW & AUTH & CAT & RT & CO & INV & NOTE --- RD

    CAT -. "/internal/stock · /internal/flash-sales<br/>DataLoader + breaker, 300 ms" .-> INV
    CO -. "/internal/reservations · /internal/stock<br/>Redis breaker, 2 s / 800 ms" .-> INV
    CO -. "/internal/variants (cold cache)" .-> CAT
    INV -. "/internal/variants (seeding)" .-> CAT
    PAY -. "/internal/orders (cold projection)" .-> CO
    GW -. "JWKS (cached)" .-> AUTH

    AUTH & CAT & CO & INV & PAY -- "transactional outbox → publish" --> MQ
    MQ --> CAT & RT & CO & INV & PAY & NOTE & ING
    ING --> S3
    CO & INV & PAY & NOTE -- "lake:export (CDC dumps)" --> S3
    AF --> S3
    AF --> PGX
    AAPI --- PGX
```

| Layer | Component | Stack | Why this stack |
| --- | --- | --- | --- |
| Edge | edge-proxy | Nginx 1.31 | Proven TLS termination, keep-alive and WebSocket upgrade, and cheap slow-client protection before any Node process sees a byte. |
| Edge | api-gateway | Express 5 + TypeScript | Programmable policy layer: per-route token buckets in Redis Lua, automatic IP bans, JWT + blocklist, per-upstream circuit breakers, header hygiene. |
| Identity | auth-service | Express 5 + PostgreSQL + Redis | Relational integrity for users, roles and token families; Redis for the blocklist and the shared IP-ban keyspace. The only holder of the signing key. |
| Discovery | catalog-service | Express 5 + MongoDB + Elasticsearch + GraphQL | Products have deeply nested, per-category attributes (a TV's panel and ports, rice's origin and grain) that fit documents better than tables; Elasticsearch gives sub-50 ms fuzzy search, facets and suggestions; GraphQL lets the product page fetch product, price, live stock and flash price in one round trip. |
| Live updates | realtime-service | Socket.io 4 + Redis adapter | Push for order tracking, flash-sale stock and price drops; stateless replicas thanks to WebSocket-only transport and the Redis adapter. |
| Transactions | cart-order-service | Laravel 13 + MySQL 8.4 | Carts, coupons, checkout and orders are classic OLTP with row locks and unique keys; one service owns the order lifecycle. |
| Stock | inventory-service | Laravel 13 + PostgreSQL + Redis Lua | CHECK constraints, generated columns, `SELECT … FOR UPDATE` and triggers make PostgreSQL the last line of defence against overselling; Redis Lua absorbs flash-sale bursts. |
| Money | payment-service | Laravel 13 + PostgreSQL | Deferred constraint triggers enforce balanced double-entry postings at commit; partial unique indexes stop duplicate active payments. |
| Messages | notification-service | Laravel 13 + RabbitMQ + Cassandra | Write-heavy, append-only, time-series logs partitioned by customer and day; linear write scaling, with TTLs instead of deletes. |
| Storefront | storefront | Nuxt 3 + Pinia + Tailwind | SSR with stale-while-revalidate for product and category pages (search engines and fast first paint), client hydration for live stock. |
| Analytics | lake-ingestor, Spark, Airflow, analytics-api | Python 3.12, PySpark 4.0, Airflow 3.1, FastAPI | Medallion lakehouse on S3-compatible storage; batch jobs never touch the transactional databases. |

---

## 2. Bounded contexts

```mermaid
flowchart LR
    subgraph Identity["Identity & Access"]
        I1["User · Role · Address<br/>RefreshTokenFamily · IpBan"]
    end
    subgraph Catalogue["Catalogue & Discovery"]
        C1["Category · Product · Variant (SKU)<br/>SearchDocument"]
    end
    subgraph Commerce["Cart & Ordering"]
        O1["Cart · Coupon · Order<br/>OrderItem · StatusHistory"]
    end
    subgraph Stock["Inventory & Flash Sales"]
        S1["Warehouse · StockLevel · StockMovement<br/>Reservation · FlashSale"]
    end
    subgraph Money["Payments & Ledger"]
        P1["Payment · Refund · WebhookEvent<br/>LedgerAccount · LedgerTransaction"]
    end
    subgraph Engagement["Notifications & Activity"]
        N1["Delivery · InboxItem · AuditEntry<br/>ClickstreamEvent"]
    end
    subgraph Insight["Analytics"]
        A1["Fact & dimension tables<br/>KPIs · data-quality results"]
    end

    Identity -- "user.*" --> Engagement
    Catalogue -- "product.* → SKU projections" --> Commerce & Stock
    Commerce -- "order.*" --> Stock & Money & Engagement
    Stock -- "inventory.* · flash_sale.*" --> Commerce & Money & Catalogue
    Money -- "payment.*" --> Commerce & Stock & Engagement
    Commerce & Stock & Money & Engagement -- "events + CDC" --> Insight
```

| Context | Service | Invariants it alone guarantees | Data it keeps as a projection |
| --- | --- | --- | --- |
| Identity & Access | auth-service | A refresh token is used once; reuse revokes its family; a banned customer cannot obtain or use tokens; roles change only through admins. | none |
| Catalogue & Discovery | catalog-service | Unique slugs and SKUs; the search index converges to MongoDB; every price change publishes an event. | in-stock and flash flags (from `inventory.*`, `flash_sale.*`) |
| Cart & Ordering | cart-order-service | One order per idempotency key; totals recomputed on the server; status follows the state machine; coupon usage never exceeds its limit. | SKU names and prices (`product.*`), payment status (`payment.*`) |
| Inventory & Flash Sales | inventory-service | `available ≥ 0` in every hub; flash `remaining ≥ 0`; per-customer flash limits; every movement is an immutable ledger row. | SKU registry (`product.*`), order references (`order.*`) |
| Payments & Ledger | payment-service | At most one active payment per order; every webhook applied once; every ledger transaction balances; ledger rows never change. | payable orders (`order.*`, `inventory.*`) |
| Notifications & Activity | notification-service | Each event produces each channel's message at most once; customers see only their own inbox and activity. | none |
| Analytics | lake-ingestor, Spark jobs, analytics-api | Gold tables are reproducible from bronze; data-quality checks gate publication. | everything, read-only, through events and CDC dumps |

**The SKU is the shared key.** Carts, reservations, order items, stock levels and search documents all refer to a variant by SKU, so no service needs another service's internal ids. Money crosses every boundary as an integer in minor units with a currency code.

---

## 3. Data stores (one owner each)

| Store | Owner | What lives there | Why |
| --- | --- | --- | --- |
| PostgreSQL `auth_db` | auth-service | users, roles, addresses, refresh-token families, login attempts, outbox | Unique e-mails, foreign keys and transactional family revocation. |
| Redis `auth:*`, `security:*` | auth-service writes; api-gateway and realtime read | access-token blocklist (`jti` and per-user `revoked_before`), refresh grace cache, IP bans | Microsecond lookups on every request; TTLs match token lifetimes. |
| MongoDB `catalog` (replica set) | catalog-service | categories, products with nested variants and attributes, outbox | Schema flexibility per category; multi-document transactions keep product writes and outbox rows atomic. |
| Elasticsearch `products` alias | catalog-service | denormalised search documents | Fuzzy matching, Bangla-transliteration synonyms ("chal" finds rice), facets and suggestions in milliseconds; versioned indices behind an alias for zero-downtime reindexing. |
| Redis `catalog:*` | catalog-service | product cache, stampede mutexes, Bloom filter, search cache | Shields MongoDB from hot products and from lookups of slugs that never existed. |
| MySQL `cart_order` | cart-order-service | carts, coupons, orders, items, status history, idempotency keys, outbox, catalogue projection | OLTP with row locks and unique keys; the record of what customers bought. |
| PostgreSQL `inventory_db` | inventory-service | hubs, stock levels (generated `available` with `CHECK ≥ 0`), append-only stock movements, reservations, flash sales | Constraints make overselling impossible even if application code is wrong. |
| Redis `inv:*` | inventory-service | flash-sale counters, holds, per-customer counts, Redlock keys | Lua scripts serialise the burst of a flash sale at memory speed. |
| PostgreSQL `payment_db` | payment-service | payments, refunds, webhook events, chart of accounts, ledger transactions and entries | Deferred triggers enforce double-entry balance; immutability triggers keep an audit-grade ledger. |
| Cassandra `notifications` | notification-service | delivery logs, inbox, audit trail, cart activity and clickstream by customer and day; dedupe claims | Append-heavy time series with bounded partitions (`(user_id, day)`) and TTL-based expiry. |
| Redis `rt:*` | realtime-service | flash and stock snapshots for polling clients, per-customer event streams, dedupe, adapter channels | Lets any replica answer pull requests and replay missed events. |
| Object store `lake` | lake-ingestor, Laravel exporters, Spark | bronze JSONL, silver and gold Parquet | Cheap, durable and separate from the transactional databases. |
| PostgreSQL `analytics_db` | analytics-api (Airflow loads it) | small gold aggregates, freshness, data-quality results | Fast dashboard queries without scanning the lake. |

**No service reads another service's tables.** Data from elsewhere arrives as events (a local projection) or through an `/internal` HTTP call when it must be live (stock and reservations).

---

## 4. Communication

### 4.1 Synchronous calls (only where an answer is needed now)

| Caller → callee | Call | Why synchronous | Protection |
| --- | --- | --- | --- |
| Browser → everything | REST `/api/v1/*`, GraphQL `/graphql`, Socket.io | a person is waiting | gateway policies, breakers, timeouts |
| api-gateway → auth-service | `GET /.well-known/jwks.json` | key rotation | cached with cooldown; PEM fallback |
| catalog (GraphQL) → inventory | `GET /internal/stock?skus=` (one batch per request via DataLoader), `GET /internal/flash-sales` | product page shows live stock and flash price | opossum, 300 ms; on failure `stock: null`, `stockStatus: UNKNOWN`, `extensions.degraded` |
| cart-order → inventory | `GET /internal/stock` (add to cart), `POST /internal/reservations` (checkout) | stock must be held before the order exists | Redis-backed breaker shared by every PHP-FPM worker, 800 ms / 2 s; fallbacks in §5.1 |
| cart-order → catalog | `GET /internal/variants` | price for a SKU not yet in the projection | breaker, 1 s |
| payment → cart-order | `GET /internal/orders/{number}` | intent created before `order.created` arrived | breaker; otherwise 409 `PAYMENT_NOT_READY` with `Retry-After` |
| payment → providers | intents, refunds | provider APIs | breaker per provider, 5 s |

### 4.2 Asynchronous events (everything else)

Every producer writes its event to an **outbox table in the same transaction** as the state change; a relay publishes it with publisher confirms. Every consumer records the event id in **`processed_messages`** in the same transaction as its effect, so redelivery is harmless.

```mermaid
flowchart LR
    subgraph Producers
        A[auth]
        C[catalog]
        O[cart-order]
        I[inventory]
        P[payment]
        N["notification<br/>(activity.tracked)"]
    end
    X{{"ecommerce.events<br/>topic"}}
    U[["ecommerce.unrouted<br/>(alternate exchange)"]]
    D{{"ecommerce.dlx<br/>direct"}}
    A & C & O & I & P & N --> X
    X -. "no binding" .-> U

    X -- "product.* · inventory.stock_level_changed · flash_sale.started/ended" --> Q1["catalog.search-sync"]
    X -- "product.updated/deleted" --> Q2["catalog.cache-invalidation"]
    X -- "product.* · inventory.* · payment.*" --> Q3["cart-order.events"]
    X -- "product.* · order.* · payment.succeeded/failed" --> Q4["inventory.events"]
    X -- "order.* · inventory.reserved/failed/commit_failed" --> Q5["payment.events"]
    X -- "payment.webhook_received" --> Q6["payment.webhooks"]
    X -- "user.* · security.* · cart.* · order.* · payment.* · low_stock · flash_sale.started" --> Q7["notification.events"]
    X -- "order.* · payment.* · flash_sale.* · stock · price_dropped · sessions_revoked" --> Q8["realtime.events"]
    X -- "#" --> Q9["analytics.lake"]

    Q3 -. "handler failed: per-message TTL 1·2·4·8 s" .-> R3["cart-order.events.retry"]
    R3 -. "TTL expires → back to the queue" .-> Q3
    Q3 -. "5th failure or malformed" .-> D
    D --> DLQ3["cart-order.events.dlq"]
```

Every consuming queue `Q` has the same trio: `Q` (quorum, dead-letters to `ecommerce.dlx`), `Q.retry` (classic, per-message TTL, dead-letters back to `Q`) and `Q.dlq` (quorum). Back-off is 1, 2, 4, 8 … seconds capped at 60; after `MESSAGING_MAX_ATTEMPTS` (5) the message goes to its DLQ with `x-last-error` and `x-first-failed-at` headers. `messaging:dlq-stats` shows depths and `messaging:replay-dlq --queue=Q` moves messages back after a fix. The topology is declared at boot from [infra/rabbitmq/definitions.json](../infra/rabbitmq/definitions.json) and again, with identical arguments, by each consumer.

**Correlation:** every envelope carries `correlation_id` (from the original `X-Correlation-ID`) and `causation_id` (the event that caused it), so one checkout can be followed across nine processes in Kibana.

---

## 5. Key flows

### 5.1 Checkout (choreographed saga with one synchronous step)

```mermaid
sequenceDiagram
    autonumber
    actor Cu as Customer
    participant GW as api-gateway
    participant CO as cart-order
    participant INV as inventory
    participant MQ as RabbitMQ
    participant PAY as payment
    participant PSP as Provider

    Cu->>GW: POST /api/v1/checkout (Idempotency-Key, expected_total_minor)
    GW->>CO: JWT verified, checkout bucket (5 per customer)
    CO->>CO: claim idempotency key (unique customer + key)
    CO->>CO: re-price from projection (409 PRICE_CHANGED on mismatch)
    CO->>INV: POST /internal/reservations {reference: order_number}
    alt stock held
        INV-->>CO: 201 (FOR UPDATE in SKU order, all or nothing)
    else not enough stock
        INV-->>CO: 409, customer gets 409 INSUFFICIENT_STOCK, nothing created
    else inventory down or breaker open
        CO->>CO: regular items: stock_status UNCONFIRMED; flash items: 503
    end
    CO->>CO: one transaction: order PENDING + items + outbox order.created + key completed
    CO-->>Cu: 201 order (replays return the same order with Idempotency-Replayed: true)
    MQ-->>INV: order.created: attach hold (or reserve now if UNCONFIRMED)
    MQ-->>PAY: order.created: COD authorised, or online payment PENDING (15 min)
    Cu->>PAY: POST /payments/intents (Idempotency-Key), redirect to provider
    PSP->>GW: signed webhook
    GW->>PAY: verify signature, store, 200 at once
    PAY->>MQ: payment.webhook_received, worker applies it: payment.succeeded + ledger
    MQ-->>CO: payment.succeeded: CONFIRMED, order.confirmed
    MQ-->>INV: payment.succeeded: commit under Redlock + FOR UPDATE (or commit_failed, then refund)
```

Compensations: `inventory.reservation_failed` cancels the order and the pending payment; `payment.failed` (declined, or expired after 15 minutes) cancels the order and releases the hold; `inventory.commit_failed` (a late payment for stock that has gone) triggers an automatic refund; cancelling a confirmed order restocks committed units and refunds. Holds expire after 600 seconds unless attached to an order, and the inventory scheduler sweeps every 5 seconds, so a crash anywhere never strands stock.

### 5.2 Flash sale: the last 50 units

```mermaid
sequenceDiagram
    autonumber
    actor Cu as 500 customers at once
    participant GW as api-gateway
    participant INV as inventory
    participant R as Redis (Lua)
    participant PG as PostgreSQL
    participant RT as realtime

    Cu->>GW: POST /flash-sales/{id}/reservations (flash bucket per customer)
    GW->>INV: forwarded with verified identity
    INV->>R: EVALSHA reserve.lua (keys hash-tagged by sale id)
    Note over R: one script, run atomically:<br/>reclaim expired holds, LIVE and in window,<br/>per-customer limit, stock ≥ q, decrement and record hold
    alt success (exactly 50 times)
        R-->>INV: OK, remaining
        INV->>PG: UPDATE flash_sales SET remaining = remaining − q (CHECK ≥ 0)<br/>+ reservation HELD + movement + outbox, one transaction
        INV-->>Cu: 201 reservation (expires in 10 min)
        PG-->>RT: flash_sale.stock_changed to every subscriber
    else sold out, limit reached or not live (450 times)
        R-->>INV: status code
        INV-->>Cu: 409 SOLD_OUT or 422 PURCHASE_LIMIT_EXCEEDED, PostgreSQL untouched
    end
    Note over INV,PG: Redis down: same path on PostgreSQL alone,<br/>SELECT … FOR UPDATE with lock_timeout 2 s (then 503),<br/>and a reconcile rebuilds Redis from PostgreSQL under Redlock
```

Two independent guards stand between a burst and an oversell: the Lua script (serialised by Redis) and the PostgreSQL `CHECK (remaining_quantity >= 0)`. If they ever disagree, the database wins, the Redis hold is released, the customer gets `SOLD_OUT`, and `flash_redis_pg_mismatch_total` raises an alert.

### 5.3 Refresh-token rotation and reuse detection

```mermaid
sequenceDiagram
    autonumber
    actor U as Browser
    actor A as Someone with a stolen cookie
    participant AUTH as auth-service
    participant R as Redis
    U->>AUTH: POST /auth/refresh (token T1)
    AUTH->>AUTH: T1 valid: mark used, issue T2 in the same family
    AUTH->>R: cache T1 → T2 for 10 s (AES-GCM) so concurrent tabs get the same T2
    AUTH-->>U: new access token + Set-Cookie T2
    A->>AUTH: POST /auth/refresh (T1, 30 s later)
    AUTH->>AUTH: T1 already rotated, outside the grace window: reuse
    AUTH->>AUTH: revoke the whole family, bump token_version
    AUTH->>R: auth:bl:user:{id} = now (every older access token is dead)
    AUTH-->>A: 401 REFRESH_TOKEN_REUSED
    Note over AUTH: outbox user.sessions_revoked: realtime disconnects sockets,<br/>notification sends a security alert
```

---

## 6. Production bugs and edge cases

Each risk from the brief, the mechanism that answers it, and where it is proved.

| Risk | Mechanism | Where | Proof |
| --- | --- | --- | --- |
| **Overselling in a flash sale** | Redis Lua reservation (atomic check-and-decrement, per-customer limit, reclaim of expired holds) + PostgreSQL `CHECK (remaining_quantity >= 0)` in the same request; PostgreSQL `SELECT … FOR UPDATE` path when Redis is down; reconcile under Redlock | inventory-service | concurrency integration tests (300 processes, 50 units); k6 `flash_sale_race.js` (500 VUs, exactly 50 × 201) |
| **Overselling in normal checkout** | `SELECT … FOR UPDATE` on every stock row in SKU/hub order (no deadlocks), all or nothing; generated `available` column with `CHECK (available >= 0)` | inventory-service | concurrent last-unit test; constraint test that bypasses the application |
| **Late payment after the hold expired** | commit re-reserves if stock remains, otherwise `inventory.commit_failed` → automatic refund and cancellation | inventory, payment, cart-order | saga handler tests |
| **Duplicate orders (double clicks, retries, flaky mobile networks)** | mandatory `Idempotency-Key` on checkout and payment intents; unique `(scope, key)` row claimed before any work; canonical request hash; 409 while in progress, stored response afterwards | cart-order, payment, storefront | 20 parallel identical checkouts → 1 order; k6 `idempotent_checkout.js` (one order, one payment, one ledger transaction) |
| **Duplicate payments or double-applied webhooks** | partial unique index (one active payment per order); webhook events unique per `(provider, provider_event_id)`; ledger transactions unique per idempotency key; consumer dedupe | payment-service | 20 concurrent identical webhooks → one CAPTURE |
| **Forged webhooks** | Stripe-style `t=…,v1=…` HMAC with 300 s tolerance and secret rotation; bKash HMAC over timestamp and body; SSLCommerz `verify_sign` plus HMAC; constant-time comparison; amounts must match exactly | payment-service | signature tests; smoke test sends a tampered webhook → 401 |
| **Stolen refresh tokens** | one-time rotation, family revocation on reuse, `token_version` bump, per-user blocklist, `user.sessions_revoked` | auth-service | reuse tests; smoke test replays an old cookie |
| **Revoked access tokens still accepted** | blocklist keys checked at the gateway, in auth and in realtime (`jti` and `revoked_before`), with a configurable fail-open or fail-closed mode | api-gateway, auth, realtime | gateway JWT tests |
| **Token forgery** | RS256 only, `kid` from the JWKS, issuer/audience/type checks, 5 s clock skew; `alg: none` and HS256 rejected | every verifier | gateway and auth tests; Postman negative folder |
| **Bots, scrapers, credential stuffing, DDoS** | Nginx connection limits and timeouts; per-route token buckets (one Lua script per request); automatic IP ban after 100 rejections in 60 s; credential-stuffing ban in auth; CIDR denylist; geo-blocking; 1 MB body limit | edge-proxy, api-gateway, auth | k6 `rate_limit_and_ip_ban.js` (429, then 403 `IP_BLOCKED`) |
| **Cascading failures** | per-upstream opossum breakers at the gateway; Redis-backed breakers shared across PHP-FPM workers; strict timeouts; fallbacks (UNCONFIRMED checkout, `stock: null` in GraphQL, MongoDB search when Elasticsearch is down, secondary SMS gateway) | every caller (contract §12) | `test_dlq_and_circuit_breaker.sh` stops inventory and Elasticsearch |
| **Cache stampede** | `SET NX PX` mutex per key; one loader, others wait briefly or get the stale copy; TTL jitter | catalog-service | 20 concurrent misses → 1 MongoDB read |
| **Cache penetration** | Bloom filter on Redis bitmaps rejects slugs that never existed; short-lived null caching for the rest | catalog-service | Bloom and null-cache tests |
| **Poison messages** | retry with exponential back-off, then DLQ; malformed JSON straight to DLQ; replay command | every consumer | resilience script publishes a poison event |
| **Lost events** | transactional outbox, publisher confirms, durable quorum queues, alternate exchange for unrouted events | every producer | outbox tests |
| **Out-of-order events** | revision checks on projections; status machines ignore stale transitions; "parent not found yet" throws so the retry delivers it later | cart-order, payment, inventory | handler tests |
| **Search index drift** | worker consumes `product.*` idempotently; a full reindex builds a new index and swaps the alias atomically | catalog-service | reindex tests |
| **Elasticsearch down** | breaker → MongoDB text search with `degraded: true`, then the last cached result | catalog-service | breaker test; resilience script |
| **Unstable mobile networks** | WebSocket with back-off; REST short-polling after 5 s offline; resume from the last cursor; dedupe by event id | storefront, realtime | storefront tests |
| **Clock skew** | countdowns use the server's `Date` header offset; JWT skew tolerance; webhook timestamp windows | storefront, verifiers | tests |
| **Price changed during checkout** | server re-prices and compares `expected_total_minor` → 409 `PRICE_CHANGED` with the new cart | cart-order | feature test |
| **Coupon over-use** | conditional `UPDATE … WHERE used_count < usage_limit` | cart-order | concurrent coupon test |
| **Rounding errors** | integer minor units everywhere; remainder on the last line; bcmath for provider decimals | all | pricing and ledger tests |
| **Unbalanced or edited ledger** | deferred constraint trigger (debits = credits at commit), UPDATE/DELETE refused, corrections only as reversals, `ledger:verify` | payment-service | PostgreSQL integration tests |
| **Hot partitions and tombstones** | Cassandra partitions by `(user_id, day)`, TTLs instead of deletes | notification-service | schema review; benchmark seeder |
| **Duplicate notifications** | lightweight-transaction claim per event and per `(event, channel)` | notification-service | concurrent dedupe test |

---

## 7. Security

- **Edge:** TLS 1.2/1.3 and HSTS at Nginx; the gateway strips identity headers sent by clients (`X-User-Id`, `X-User-Roles`, `X-Internal-Token`, `X-Gateway-Verified`) and adds verified ones; `/internal/*` and `/metrics` are never routed from outside.
- **Tokens:** 15-minute RS256 access tokens kept in memory by the storefront; 7-day refresh tokens in an `HttpOnly; Secure; SameSite=Strict` cookie scoped to `/api/v1/auth`; refresh tokens stored only as SHA-256 hashes.
- **Passwords:** scrypt (memory-hard) with per-user salts; legacy bcrypt hashes upgraded on the next sign-in; a common-password list; per-account lockout and per-IP credential-stuffing bans; timing-safe comparisons and a dummy hash for unknown accounts.
- **Service to service:** `X-Internal-Token` compared in constant time on a private network in development; in Kubernetes, NetworkPolicies plus mTLS from a service mesh.
- **Least privilege:** each database has its own role with no grants on the others; containers run as non-root.
- **Privacy:** e-mail addresses and phone numbers are masked in delivery logs; CDC exports leave out phone numbers and street lines; analytics works on ids.
- **Secrets:** generated by `scripts/setup.sh` into `.env` (mode 600, never committed); Kubernetes uses Secret templates meant for External Secrets or Sealed Secrets.

---

## 8. Observability

- **Correlation id:** the gateway accepts a valid `X-Correlation-ID` or mints one; every service logs it, forwards it on HTTP calls and copies it into event envelopes; consumers restore it before handling, so one id ties the browser request, the saga steps and the notification together.
- **Logs:** JSON from every process (`pino` in Node, a `stderr_json` channel in Laravel, structured logging in Python) → Filebeat (filtered by the compose project label) → Elasticsearch data stream `logs-haat-default` → Kibana.
- **Metrics:** Prometheus scrapes every `/metrics` (gateway on `:9100`, workers on `:9102`): RED metrics per route, breaker states, rate-limit and ban counters, queue depths (RabbitMQ's built-in exporter), outbox backlog, the flash-sale mismatch counter.
- **Dashboards (Grafana):** platform overview, checkout and flash sale, RabbitMQ and DLQs, edge security, business KPIs from `analytics_db`.
- **Alerts:** high error ratio, p95 latency, breaker open, any DLQ message, growing backlogs, the oversell invariant, data store down; Airflow deadline alerts for late pipelines.

---

## 9. Data platform

```mermaid
flowchart LR
    MQ{{"RabbitMQ<br/>analytics.lake (#)"}} --> ING["lake-ingestor<br/>ack after upload"]
    ING --> BE["bronze/events/type=…/dt=…/hour=…<br/>JSONL.gz"]
    CO["cart-order"] & INV["inventory"] & PAY["payment"] & NOTE["notification"] -- "lake:export (hourly / daily)" --> BC["bronze/cdc/service/table/dt=…<br/>JSONL.gz"]
    BE & BC --> S1["bronze_to_silver<br/>schemas · dedupe · conform"]
    S1 --> SIL["silver/ Parquet by dt"]
    SIL --> S2["silver_to_gold<br/>star schema + aggregates"]
    S2 --> GOLD["gold/ Parquet<br/>fact_orders · dim_* · agg_*"]
    GOLD --> DQ["data_quality<br/>fails the run on critical checks"]
    DQ --> PUB["publish to analytics_db"]
    PUB --> API["analytics-api"] --> ADMIN["storefront /admin dashboards<br/>+ Grafana"]
    AF["Airflow 3.1<br/>lakehouse_daily · lakehouse_hourly<br/>deadline alerts"] -. orchestrates .-> S1 & S2 & DQ & PUB
```

- **Two ingestion paths, no reads from service databases:** domain events stream into bronze within a minute; services export changed rows (orders, payments, ledger entries, stock movements, delivery logs) on a schedule.
- **Gold outputs:** daily GMV and average order value by city, monthly cohort retention, the flash-sale funnel (view → reserve click → reservation → paid) with drop-off, inventory turnover and days of cover per SKU and hub.
- **Quality and timeliness:** data-quality checks (unique keys, balanced ledger, consistent totals, freshness) block publication when a critical check fails; Airflow deadline alerts and failure callbacks post to `ALERT_WEBHOOK_URL`.
- **Volume:** million-row benchmark seeders for orders (MySQL), the ledger (PostgreSQL) and delivery logs (Cassandra) feed the same exports, so the jobs run at realistic scale.

---

## 10. Deployment

### 10.1 Docker Compose profiles

| Profile | Starts | Approximate memory |
| --- | --- | --- |
| `core` | edge-proxy, api-gateway, every service with its workers and schedulers, storefront, PostgreSQL, MySQL, MongoDB, Elasticsearch, Cassandra, Redis, RabbitMQ, Mailpit | ≈ 7–8 GB |
| `analytics` (with `core`) | object store, lake-ingestor, analytics-api, Airflow (API server, scheduler, DAG processor) | + ≈ 3 GB |
| `observability` (with `core`) | Prometheus, Grafana, Redis and PostgreSQL exporters, Kibana, Filebeat | + ≈ 2 GB |
| `testing` | k6, Newman, qa-runner | on demand |

Every container has a memory limit, a health check and rotated JSON-file logs. Start order follows `depends_on: condition: service_healthy`.

### 10.2 Kubernetes

[k8s/](../k8s) holds a Kustomize base with staging and production overlays: Deployments with probes, resource limits, non-root security contexts and topology spread; HPAs for the gateway, catalog, cart-order, inventory and realtime; PodDisruptionBudgets; pre-deploy migration Jobs; an ingress with WebSocket timeouts; default-deny NetworkPolicies. Stateful systems run on operators or managed services (CloudNativePG, MySQL Operator, MongoDB, ECK, K8ssandra, Redis, RabbitMQ Cluster Operator, S3).

### 10.3 Scaling notes

- Stateless tiers (gateway, catalog, realtime, the Laravel APIs) scale horizontally; workers scale as competing consumers; schedulers run once (`onOneServer`).
- Flash-sale throughput is bounded by one Redis shard per sale (keys are hash-tagged by sale id), which handles tens of thousands of reservations per second; PostgreSQL sees only the successful ones.
- Search scales with Elasticsearch replicas; the catalogue cache absorbs hot products.
- Production splits Redis into edge, cache and inventory instances, so a cache flood can never evict rate-limit or flash-sale state.

---

## 11. Testing

| Level | Where | What |
| --- | --- | --- |
| Unit and feature | each service (`npm test`, `php artisan test`, `pytest`, `vitest`) | domain rules, handlers, error codes, signatures, pricing, policies |
| Integration | each service, against throwaway PostgreSQL, MySQL, Redis, MongoDB and Cassandra containers | concurrency (exactly-N reservations, one order per key, one capture per webhook), constraints and triggers, Lua scripts |
| Load | `tests/automation/k6` | flash-sale race, rate limiting and IP ban, search latency, idempotent checkout |
| End to end | `tests/automation/smoke_test.sh` | health, sign-in, rotation and replay detection, search, cart, checkout, signed webhook, tracking, with a PASS/FAIL table |
| Resilience | `tests/automation/test_dlq_and_circuit_breaker.sh` | stops inventory and Elasticsearch, publishes poison messages, replays the DLQ |
| Manual and security | `tests/automation/postman` | happy paths and negative security cases |

---

## 12. Development compromises

These keep the whole platform runnable on one workstation. In production each is a configuration change, not a code change.

| Development | Production |
| --- | --- |
| One PostgreSQL server holds `auth_db`, `inventory_db`, `payment_db`, `airflow_db` and `analytics_db`, each with its own role and no cross-grants | separate clusters (CloudNativePG or a managed service) |
| One Redis with key prefixes per owner | three instances: edge, cache, inventory (with persistence, and Redlock across independent nodes) |
| Single-node Elasticsearch, a one-member MongoDB replica set, one Cassandra node (replication factor 1) | three-node clusters; Cassandra `NetworkTopologyStrategy` |
| Self-signed TLS certificate, HTTP also served | certificates from cert-manager, HTTP redirected to HTTPS |
| SeaweedFS S3 gateway as the object store (MinIO images could not be pulled) | Amazon S3 or another S3-compatible store |
| Spark `local[2]` inside Airflow | a Spark cluster (Kubernetes operator, EMR or Dataproc) |
| Sandbox payment providers that sign real-format webhooks | provider credentials and live webhook endpoints |
| `GATEWAY_BYPASS_TOKEN` set, so load tests from one machine are not banned | empty (feature off) |
| GraphQL introspection on | off |
