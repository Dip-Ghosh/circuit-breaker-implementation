# Service contracts (v2)

This file is the single source of truth for how the services talk to each other, to the storefront and to the data platform. **Change this file first, then the code.** Anything not written here is private to one service.

- **Public API:** `/api/v1/...` and `/graphql`, reached only through the edge (`https://localhost:9443`, or `http://localhost:9080` in development). The API gateway forwards the path unchanged.
- **Internal API:** `/internal/...`, service to service on the private network only. The gateway never routes it. Every call carries `X-Internal-Token: $INTERNAL_SERVICE_TOKEN` (constant-time compared; 403 otherwise). In Kubernetes this is backed by mTLS from the service mesh.
- **Events:** RabbitMQ topic exchange `ecommerce.events`. Routing key = event type.

Contents: [1 Services](#1-services-ports-and-data-ownership) · [2 Cross-cutting rules](#2-cross-cutting-rules) · [3 Authentication](#3-authentication-and-the-shared-security-keyspace) · [4 Events](#4-event-envelope-and-delivery) · [5 Event catalogue](#5-event-catalogue) · [6 Topology](#6-rabbitmq-topology) · [7 Sagas](#7-sagas-and-state-machines) · [8 Public API](#8-public-api) · [9 Internal API](#9-internal-api) · [10 Realtime](#10-realtime-protocol) · [11 Redis keys](#11-redis-keyspaces) · [12 Resilience settings](#12-resilience-settings)

---

## 1. Services, ports and data ownership

| Service | Path | Stack | Listens on | Owns (database per service) |
| --- | --- | --- | --- | --- |
| edge-proxy | `gateway/nginx` | Nginx | `edge-proxy:80`, `:443` | TLS certificates |
| api-gateway | `gateway/api-gateway` | Express 5 + TypeScript | `api-gateway:8000` | Redis `gw:*` (rate-limit buckets, abuse counters); enforces `security:ipban:*` |
| auth-service | `services/auth-service` | Express 5 + TypeScript | `auth-service:3001` | PostgreSQL `auth_db`; Redis `auth:*`, `security:*` |
| catalog-service (+ `catalog-worker`) | `services/catalog-service` | Express 5 + TypeScript + GraphQL | `catalog-service:3002` | MongoDB `catalog`; Elasticsearch `products*`; Redis `catalog:*` |
| realtime-service | `services/realtime-service` | Express 5 + TypeScript + Socket.io | `realtime-service:3003` | Redis `rt:*` and the Socket.io adapter channels |
| cart-order-service (+ worker, scheduler) | `services/cart-order-service` | Laravel 13 (PHP 8.4) | `cart-order-service:8080` | MySQL `cart_order`; Redis `co:*` |
| inventory-service (+ worker, scheduler) | `services/inventory-service` | Laravel 13 (PHP 8.4) | `inventory-service:8080` | PostgreSQL `inventory_db`; Redis `inv:*` |
| payment-service (+ worker, scheduler) | `services/payment-service` | Laravel 13 (PHP 8.4) | `payment-service:8080` | PostgreSQL `payment_db` |
| notification-service (+ worker, scheduler) | `services/notification-service` | Laravel 13 (PHP 8.4) | `notification-service:8080` | Cassandra keyspace `notifications`; Redis `notif:*` |
| storefront | `frontend/storefront` | Nuxt 3 (SSR) + Pinia + Tailwind | `storefront:3000` | none |
| lake-ingestor | `analytics/lake-ingestor` | Python 3.12 | none | object store bucket `lake` (prefix `bronze/`) |
| analytics-api | `analytics/analytics-api` | Python 3.12 + FastAPI | `analytics-api:8090` | PostgreSQL `analytics_db` (gold serving tables) |
| airflow | `analytics/airflow` | Airflow 3.1 + PySpark 4.0 | `airflow-apiserver:8080` | PostgreSQL `airflow_db`; object store `silver/`, `gold/` |

Rules:

- **No service reads another service's database.** Data from elsewhere arrives as events (a local projection) or through an `/internal` call. In development the three PostgreSQL databases share one server, but each has its own role with no grants on the others; in production each gets its own cluster.
- Every HTTP service exposes `GET /health/live` (process up, no dependency checks), `GET /health/ready` (dependencies reachable; returns `{"status":"ok"|"degraded"|"down","checks":{...},"circuits":{...}}` with 200 for ok/degraded and 503 for down) and `GET /metrics` (Prometheus text format) on the service port; the API gateway serves its own metrics on a separate port `9100` and refuses `/metrics` and `/internal/*` from outside. Workers without an HTTP port (catalog-worker, lake-ingestor) expose metrics on `9102`.
- Laravel services run three processes from one image: the **API** (nginx + PHP-FPM, migrates its own database on start), the **worker** (`php artisan messaging:work`: outbox relay + consumer) and the **scheduler** (`php artisan schedule:work`).

## 2. Cross-cutting rules

### 2.1 Headers

| Header | Direction | Meaning |
| --- | --- | --- |
| `X-Correlation-ID` | request and response, every hop | One id per customer action. The gateway keeps a valid incoming value (`^[A-Za-z0-9._:-]{8,128}$`) or mints a UUID v4. Services copy it to every outgoing HTTP call, into every event envelope (`correlation_id`), into the AMQP `correlation_id` property and `x-correlation-id` header, and into every log line. `X-Request-ID` is accepted as an alias on the way in. |
| `Idempotency-Key` | request | **Required** on `POST /api/v1/checkout` and `POST /api/v1/payments/intents` (428 `IDEMPOTENCY_KEY_REQUIRED` without it). Optional on `POST /api/v1/flash-sales/{id}/reservations`. 8–100 printable ASCII characters. |
| `Idempotency-Replayed` | response | `true` when the body is a stored replay of an earlier request with the same key. |
| `X-Internal-Token` | internal calls | Shared secret for `/internal/*`. Never forwarded by the gateway; stripped from external requests. |
| `X-Calling-Service` | internal calls | Caller's service name, for logs and metrics. |
| `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`, `Retry-After` | response | Set by the gateway on every rate-limited route; `Retry-After` on 429, on 403 `IP_BLOCKED` and on 503. |
| `X-Gateway-Bypass` | request | Synthetic-traffic token for load tests. Skips rate limiting and IP bans **only** when it equals `GATEWAY_BYPASS_TOKEN` (constant-time). Disabled when that variable is empty, which is the default and the only allowed value in production. |

The gateway strips client-supplied `X-User-Id`, `X-User-Roles`, `X-Internal-Token` and `X-Gateway-Verified` before proxying.

### 2.2 Errors

Every error response from every service uses one shape (a superset of Laravel's default):

```json
{
  "message": "Only 3 left in stock.",
  "code": "INSUFFICIENT_STOCK",
  "errors": { "items.0.quantity": ["Only 3 left in stock."] },
  "details": { "unavailable": [ { "sku": "GRC-RICE-MINIKET-5KG", "requested": 5, "available": 3 } ] },
  "correlation_id": "6f1c0d0e-3b5f-4a39-9a37-0f1a7b8f2c11"
}
```

`errors` (field → messages) appears on validation failures; `details` carries machine-readable context. Messages are in plain British English, written for the customer.

| Code | HTTP | When |
| --- | --- | --- |
| `VALIDATION_FAILED` | 422 | Input failed validation |
| `UNAUTHENTICATED` | 401 | Missing, malformed, expired or wrongly signed token |
| `TOKEN_REVOKED` | 401 | Token is on the blocklist (logout, ban, session revoked) |
| `INVALID_CREDENTIALS` | 401 | Wrong e-mail or password |
| `REFRESH_TOKEN_INVALID` / `REFRESH_TOKEN_EXPIRED` / `REFRESH_TOKEN_REUSED` | 401 | Refresh failed; `REUSED` also revoked the whole token family |
| `FORBIDDEN` | 403 | Authenticated but lacks the role or does not own the resource |
| `ACCOUNT_SUSPENDED` | 403 | User is banned |
| `IP_BLOCKED` | 403 | Source IP is on the ban list (`Retry-After` = seconds left) |
| `GEO_BLOCKED` | 451 | Request country is not served |
| `NOT_FOUND` | 404 | Unknown resource or route |
| `CONFLICT` | 409 | State does not allow the action (for example an order past `CONFIRMED`) |
| `INSUFFICIENT_STOCK` | 409 | Not enough stock to reserve |
| `SOLD_OUT` | 409 | Flash sale has no units left |
| `SALE_NOT_ACTIVE` | 409 | Flash sale not started, paused or ended |
| `PURCHASE_LIMIT_EXCEEDED` | 422 | Per-customer flash-sale limit reached |
| `RESERVATION_INVALID` | 409 | Flash reservation missing, expired, released or owned by someone else |
| `PRICE_CHANGED` | 409 | `expected_total_minor` differs from the freshly priced total (`details.cart` has the new pricing) |
| `PAYMENT_NOT_READY` | 409 | The order is not payable yet (stock still being reserved); retry after `Retry-After` |
| `ALREADY_PAID` | 409 | The order already has a successful payment |
| `IDEMPOTENCY_KEY_REQUIRED` | 428 | Header missing on an endpoint that requires it |
| `IDEMPOTENCY_KEY_REUSED` | 422 | Same key, different request body |
| `IDEMPOTENCY_IN_PROGRESS` | 409 | Same key, first request still running (`Retry-After: 1`) |
| `ACCOUNT_LOCKED` | 423 | Too many failed sign-ins for this account |
| `PAYLOAD_TOO_LARGE` | 413 | Body over the limit (gateway: 1 MB; JSON APIs: 100 KB) |
| `RATE_LIMITED` | 429 | Token bucket empty |
| `INVALID_SIGNATURE` | 401 | Webhook signature missing, wrong, or outside the replay window |
| `SERVICE_UNAVAILABLE` | 503 | A dependency is down or its circuit is open |
| `UPSTREAM_TIMEOUT` | 504 | The gateway's upstream did not answer in time |

`IP_BLOCKED` carries `details: {ip, retry_after_seconds, source}`; `RATE_LIMITED` carries `details: {policy, retry_after_seconds}`; `GEO_BLOCKED` carries `details: {country}`.

### 2.3 Edge routing and rate-limit policies (api-gateway)

Order of checks on every request: correlation id → bypass token → static CIDR denylist → Redis IP ban → geo-block → body-size limit → JWT (verify + blocklist; a bad token is 401 even on optional routes) → token bucket → proxy (per-upstream circuit breaker and timeout). Every 429 increments `gw:abuse:{ip}`; `IPBAN_THRESHOLD` (100) rejections within `IPBAN_WINDOW_SECONDS` (60) bans the IP for `IPBAN_TTL_SECONDS` (900), atomically in one Lua script.

| Route (first match wins) | Upstream | Token at gateway | Policy (key: capacity, refill) | Timeout |
| --- | --- | --- | --- | --- |
| `POST /api/v1/auth/login`, `POST /api/v1/auth/register` | auth | — | `auth-strict` (IP: 10, 10/min) | 10 s |
| `POST /api/v1/auth/refresh` | auth | — | `auth-refresh` (IP: 30, 30/min) | 10 s |
| `/api/v1/admin/users*`, `/api/v1/admin/security/*` | auth | required | `admin` (user: 60, 20/s) | 10 s |
| `/api/v1/account/activity` | notification | required | `default` | 10 s |
| `/api/v1/auth/*`, `/api/v1/account/*`, `/.well-known/jwks.json` | auth | optional | `default` (user or IP: 60, 30/s) | 10 s |
| `/api/v1/catalog/*` | catalog | optional | `catalog` (IP: 100, 50/s) | 3 s |
| `/graphql` | catalog | optional | `graphql` (user or IP: 60, 20/s) | 5 s |
| `/api/v1/admin/catalog/*` | catalog | required | `admin` | 30 s |
| `POST /api/v1/checkout` | cart-order | required | `checkout` (user: 5, 10/min) | 15 s |
| `/api/v1/cart*` | cart-order | optional | `default` | 10 s |
| `/api/v1/orders*` | cart-order | required | `default` | 10 s |
| `/api/v1/admin/orders*`, `/api/v1/admin/coupons*` | cart-order | required | `admin` | 10 s |
| `/api/v1/inventory/*` | inventory | optional | `catalog` | 3 s |
| `/api/v1/flash-sales*` | inventory | `GET` optional, otherwise required | `flash` (user or IP: 10, 5/s) | 5 s |
| `/api/v1/admin/inventory*`, `/api/v1/admin/warehouses*`, `/api/v1/admin/flash-sales*` | inventory | required | `admin` | 10 s |
| `/api/v1/payments/webhooks/*` | payment | — | `webhook` (IP: 200, 100/s) | 10 s |
| `/api/v1/payments*` | payment | required | `payment` (user: 10, 1/s) | 15 s |
| `/api/v1/admin/payments*`, `/api/v1/admin/ledger*` | payment | required | `admin` | 10 s |
| `/api/v1/notifications*` | notification | required | `default` | 10 s |
| `/api/v1/activity/*` | notification | optional | `activity` (IP: 30, 5/s) | 5 s |
| `/api/v1/admin/notifications*` | notification | required | `admin` | 10 s |
| `/api/v1/realtime/updates` | realtime | required | `poll` (user or IP: 20, 2/s) | 5 s |
| `/api/v1/realtime/*` | realtime | optional | `poll` | 5 s |
| `/socket.io/*` (HTTP and WebSocket upgrade) | realtime | checked by realtime on handshake | `ws` (IP: 10, 1/s) | none for upgraded sockets |
| `/api/v1/admin/analytics/*` | analytics-api | required | `admin` | 15 s |
| `/health/live`, `/health/ready` | gateway itself | — | none | — |
| `/gateway/health/services` | gateway itself: every upstream's `/health/ready` | bypass token or `admin` | `admin` | 3 s each |
| `/internal/*`, `/metrics`, `*/metrics` | refused: 404 `NOT_FOUND` | | | |
| `/api/*` (anything else) | 404 `NOT_FOUND` | | | |
| everything else | storefront (Nuxt SSR) | — | `web` (IP: 100, 30/s) | 15 s |

### 2.4 Data conventions

- **Money is always an integer in minor units** (poisha for BDT, cents for USD) with an ISO 4217 currency code, in every database column, event and API field. Field names end in `_minor`. Orders are charged in `BDT`; the catalogue also stores `USD` list prices for display. Rounding remainders go to the last line.
- **Timestamps** are ISO-8601 UTC with milliseconds (`2026-12-31T10:00:00.000Z`). The storefront displays them in `Asia/Dhaka`.
- **Identifiers:** users have integer ids (`sub` in the JWT is the id as a string). Products have a MongoDB ObjectId string `id` and a unique `slug`. **The SKU is the cross-service key for anything sellable** (cart lines, reservations, order items, stock). Orders are addressed by `order_number` (`ORD-YYYYMMDD-XXXXXX`), payments by `payment_ref` (`PAY-…`), reservations by UUID, flash sales by integer id.
- **Pagination:** `?page=1&per_page=24` (max 100) → `"meta": {"page": 1, "per_page": 24, "total": 1203, "last_page": 51}`.
- **Roles** (JWT `roles` claim): `admin`, `ops_manager`, `catalog_manager`, `finance_analyst`, `support_agent`, `customer`.

## 3. Authentication and the shared security keyspace

auth-service is the only token issuer. It signs **RS256** access tokens with `infra/keys/jwt-private.pem` and publishes the public key at `GET /.well-known/jwks.json` (with `kid` = RFC 7638 thumbprint). Verifiers fetch the JWKS once, cache it (10 minutes; refetch on an unknown `kid` at most once a minute) and fall back to `JWT_PUBLIC_KEY_PATH`. Only `RS256` is accepted; `alg: none` and HMAC algorithms are rejected.

Access-token claims:

```json
{
  "iss": "auth-service", "aud": "ecommerce", "typ": "access",
  "sub": "42", "email": "rahima.akter@example.com", "name": "Rahima Akter",
  "roles": ["customer"], "ver": 3,
  "jti": "5c0e8a5e-…", "iat": 1798700000, "exp": 1798700900
}
```

| Item | Rule |
| --- | --- |
| Access token | 15 minutes (`JWT_ACCESS_TTL_SECONDS=900`). Verifiers allow 5 s clock skew. |
| Refresh token | Opaque 384-bit random string, **7 days** absolute lifetime, only its SHA-256 hash is stored. Cookie `refresh_token`: `HttpOnly; Secure; SameSite=Strict; Path=/api/v1/auth`. |
| Rotation | Every `POST /api/v1/auth/refresh` revokes the presented token and issues a child in the same family. |
| Concurrent refresh | A token rotated less than `REFRESH_REUSE_GRACE_SECONDS` (10) ago may be presented again: the caller gets the **same** successor pair (cached, encrypted, in `auth:refresh-grace:*`). This stops two browser tabs from logging each other out. |
| Reuse detection | A rotated token presented after the grace window means it was stolen: the whole family is revoked, `token_version` is bumped, the user's access tokens are blocklisted (`auth:bl:user`), `user.sessions_revoked` is published, and the response is 401 `REFRESH_TOKEN_REUSED`. |
| Logout | Blocklists the current `jti` until its `exp` and revokes the device's refresh family. |
| Logout everywhere, ban, role change | Revoke every family, bump `token_version`, set `auth:bl:user:{id}`. |

**Blocklist keys (Redis, written by auth-service, read by api-gateway, realtime-service and auth-service):**

| Key | Value | TTL | Check |
| --- | --- | --- | --- |
| `auth:bl:jti:{jti}` | `1` | until the token's `exp` | token rejected if present |
| `auth:bl:user:{userId}` | epoch seconds `revoked_before` | access TTL + 60 s | token rejected if `iat <= revoked_before` |

**IP ban list (Redis, shared keyspace owned by edge security):**

| Key | Value | TTL | Written by |
| --- | --- | --- | --- |
| `security:ipban:{ip}` | JSON `{"reason","source","banned_at","expires_at"}` | ban length | api-gateway (rate-limit abuse), auth-service (credential stuffing), admins (via auth-service API) |
| `security:ipban:index` | sorted set ip → expiry epoch | none (pruned on read) | same writers, for listing |

Enforcement: the gateway checks the ban list before anything else; auth-service checks it again on sign-in endpoints. When Redis is unreachable, the gateway **fails open** for rate limits and bans (logged, counted in `gateway_redis_failures_total`, alerting) and follows `AUTH_BLOCKLIST_FAIL_MODE` (`open` by default; tokens are short-lived) for the blocklist.

Every service also verifies the token itself (defence in depth): the gateway's verification is a fast reject, not the only check.

## 4. Event envelope and delivery

Every message body is UTF-8 JSON:

```json
{
  "id": "0193f6f2-1d55-7c1a-9d0e-5a3f2c1b0e9d",
  "type": "order.created",
  "version": 1,
  "source": "cart-order-service",
  "occurred_at": "2026-12-31T10:00:00.000Z",
  "correlation_id": "6f1c0d0e-3b5f-4a39-9a37-0f1a7b8f2c11",
  "causation_id": null,
  "subject": "ORD-20261231-7KQ2MX",
  "data": { }
}
```

- `subject` is the aggregate the event is about (order number, SKU, payment ref, user id, flash-sale id). `causation_id` is the id of the event this one reacts to (`null` for a customer action).
- AMQP properties: `message_id` = `id`, `type` = `type`, `correlation_id`, `content_type: application/json`, `delivery_mode: 2` (persistent), `timestamp`, `app_id` = source, and headers `x-correlation-id`, `x-event-version`.

Delivery rules, identical in every service:

1. **Transactional outbox.** The event is written to the service's own outbox in the same transaction as the state change (`outbox_messages` in SQL databases; `outbox` collection inside a MongoDB transaction in catalog-service). A relay publishes it with publisher confirms and marks it published. At-least-once.
2. **Idempotent consumers.** Each consumer records handled event ids in the same transaction as its writes (`processed_messages`; Cassandra uses a lightweight transaction `INSERT … IF NOT EXISTS`; realtime-service uses `SET rt:seen:{id} NX EX 86400`). Duplicates are acknowledged and skipped.
3. **Retry, then dead-letter.** A failed handler's message is acknowledged and re-published to `<queue>.retry` with a per-message TTL of 1 s, 2 s, 4 s, 8 s … (capped at 60 s), carrying `x-attempts` and `x-last-error` headers. After `MESSAGING_MAX_ATTEMPTS` (5) it is rejected without requeue and RabbitMQ dead-letters it to `<queue>.dlq`. An unparseable body goes straight to the DLQ. `messaging:replay-dlq` (Laravel) / `npm run dlq:replay` (Node) moves DLQ messages back after a fix.
4. **Out-of-order arrival.** A handler that needs state an earlier event creates, and finds it missing, throws: the retry delivers it later. Handlers never guess.
5. **Versioning.** Additive changes keep `version`; a breaking change publishes a new `version` alongside the old one until every consumer has moved.

## 5. Event catalogue

| Type | Publisher | Consumers |
| --- | --- | --- |
| `user.registered` | auth | notification, analytics |
| `user.logged_in` | auth | notification (audit trail), analytics |
| `user.banned` | auth | notification, analytics |
| `user.sessions_revoked` | auth | realtime (disconnect sockets), notification (audit) |
| `security.ip_banned` | auth | notification (staff alert), analytics |
| `product.created` / `product.updated` / `product.deleted` | catalog | catalog search-sync, catalog cache-invalidation, inventory, cart-order, analytics |
| `product.price_dropped` | catalog | realtime, analytics |
| `cart.updated` | cart-order | notification (cart activity), analytics |
| `cart.abandoned` | cart-order | notification (reminder), analytics |
| `order.created` | cart-order | inventory, payment, notification, realtime, analytics |
| `order.confirmed` | cart-order | notification, realtime, analytics |
| `order.status_changed` | cart-order | inventory (ship), payment (COD collected), notification, realtime, analytics |
| `order.cancelled` | cart-order | inventory, payment, notification, realtime, analytics |
| `inventory.reserved` | inventory | cart-order, payment, analytics |
| `inventory.reservation_failed` | inventory | cart-order, payment, analytics |
| `inventory.released` | inventory | cart-order, analytics |
| `inventory.committed` | inventory | analytics |
| `inventory.commit_failed` | inventory | cart-order, payment, analytics |
| `inventory.stock_level_changed` | inventory | catalog search-sync, realtime, analytics |
| `inventory.low_stock` | inventory | notification, analytics |
| `flash_sale.started` / `flash_sale.ended` | inventory | catalog search-sync, realtime, notification, analytics |
| `flash_sale.stock_changed` | inventory | realtime, analytics |
| `payment.initiated` | payment | cart-order, analytics |
| `payment.succeeded` | payment | cart-order (saga), inventory (commit), notification, realtime, analytics |
| `payment.failed` | payment | cart-order (saga), inventory (release), notification, realtime, analytics |
| `payment.refunded` | payment | cart-order, notification, realtime, analytics |
| `payment.cod_collected` | payment | analytics |
| `payment.webhook_received` | payment | payment (`payment.webhooks` work queue) |
| `activity.tracked` | notification | analytics |

### `data` schemas

```jsonc
// user.registered
{ "user_id": 42, "email": "…", "name": "…", "phone": "+8801712345678", "registered_at": "…" }
// user.logged_in
{ "user_id": 42, "ip": "203.0.113.7", "user_agent": "…", "logged_in_at": "…" }
// user.banned
{ "user_id": 42, "banned": true, "reason": "…", "actor_user_id": 1, "at": "…" }
// user.sessions_revoked
{ "user_id": 42, "reason": "logout_all" | "banned" | "refresh_reuse" | "role_change", "revoked_before": 1798700000 }
// security.ip_banned
{ "ip": "203.0.113.7", "reason": "credential_stuffing" | "rate_limit_abuse" | "manual", "source": "auth-service", "ttl_seconds": 1800, "at": "…" }

// product.created | product.updated   (full snapshot; consumers upsert)
{
  "product_id": "6773a1…", "slug": "miniket-rice", "name": "Miniket Rice", "brand": "Chashi",
  "status": "active" | "draft" | "archived",
  "category": { "slug": "rice", "name": "Rice", "path": ["groceries", "rice"] },
  "image_url": null, "icon": "pot",
  "variants": [
    { "sku": "GRC-RICE-MINIKET-5KG", "title": "5 kg", "unit": "kg", "unit_value": 5,
      "prices": { "BDT": 39000, "USD": 325 }, "compare_at_prices": { "BDT": 42000, "USD": 350 },
      "is_active": true }
  ],
  "updated_at": "…", "revision": 7
}
// product.deleted
{ "product_id": "…", "slug": "…", "skus": ["…"] }
// product.price_dropped
{ "product_id": "…", "slug": "…", "sku": "…", "currency": "BDT", "old_price_minor": 42000, "new_price_minor": 39000 }

// cart.updated
{ "cart_id": 7, "user_id": 42 | null, "anonymous_id": "uuid" | null,
  "action": "added" | "removed" | "quantity_changed" | "cleared" | "merged",
  "sku": "…" | null, "quantity": 2, "item_count": 3, "cart_total_minor": 129900, "currency": "BDT", "at": "…" }
// cart.abandoned  (items in a signed-in customer's cart, idle for CART_ABANDON_AFTER_MINUTES)
{ "cart_id": 7, "user_id": 42, "email": "…", "name": "…",
  "items": [ { "sku": "…", "product_name": "…", "quantity": 1, "unit_price_minor": 39000 } ],
  "total_minor": 39000, "currency": "BDT", "last_activity_at": "…" }

// order.created
{
  "order_number": "ORD-20261231-7KQ2MX", "user_id": 42, "email": "…", "name": "…", "phone": "…",
  "currency": "BDT",
  "subtotal_minor": 78000, "discount_minor": 0, "tax_minor": 3900, "shipping_minor": 8000, "total_minor": 89900,
  "coupon_code": null, "payment_method": "cod" | "bkash" | "sslcommerz" | "stripe",
  "shipping_address": { "recipient_name": "…", "phone": "…", "line1": "House 12, Road 5", "line2": null,
                        "area": "Dhanmondi", "city": "Dhaka", "postal_code": "1205", "country": "BD" },
  "delivery_slot": { "date": "2027-01-01", "window": "10:00-11:00" } | null,
  "items": [ { "sku": "…", "product_id": "…", "product_name": "…", "variant_title": "5 kg", "quantity": 2,
               "unit_price_minor": 39000, "line_total_minor": 81900,
               "flash_sale_id": null, "flash_reservation_id": null } ],
  "stock_status": "RESERVED" | "UNCONFIRMED",
  "reservation": { "reservation_id": "uuid", "expires_at": "…" } | null,
  "placed_at": "…"
}
// order.confirmed
{ "order_number": "…", "user_id": 42, "email": "…", "name": "…", "total_minor": 89900, "currency": "BDT",
  "payment_method": "bkash", "items": [ { "sku": "…", "quantity": 2 } ], "confirmed_at": "…" }
// order.status_changed   (PACKED, SHIPPED, OUT_FOR_DELIVERY, DELIVERED)
{ "order_number": "…", "user_id": 42, "email": "…", "name": "…", "from": "CONFIRMED", "to": "PACKED",
  "reason": null, "tracking": { "courier": "…", "tracking_number": "…", "eta": "…" } | null,
  "items": [ { "sku": "…", "quantity": 2 } ], "changed_at": "…" }
// order.cancelled
{ "order_number": "…", "user_id": 42, "email": "…", "name": "…", "status": "CANCELLED" | "FAILED",
  "reason_code": "payment_failed" | "payment_expired" | "stock_unavailable" | "commit_failed" | "customer_request" | "staff",
  "reason": "…", "coupon_code": null, "refund_required": true, "items": [ { "sku": "…", "quantity": 2 } ], "cancelled_at": "…" }

// inventory.reserved
{ "reservation_id": "uuid", "reference": "ORD-…", "user_id": 42,
  "items": [ { "sku": "…", "warehouse_code": "DHK-01", "quantity": 2, "flash_sale_id": null } ], "expires_at": "…" }
// inventory.reservation_failed   (all-or-nothing: nothing is held)
{ "reference": "ORD-…", "reason": "Miniket Rice (5 kg) has only 1 left.",
  "unavailable": [ { "sku": "…", "requested": 2, "available": 1 } ] }
// inventory.released
{ "reservation_id": "uuid", "reference": "ORD-…" | null,
  "reason": "expired" | "payment_failed" | "order_cancelled" | "customer_cancelled" | "checkout_failed",
  "items": [ { "sku": "…", "warehouse_code": "…", "quantity": 2, "flash_sale_id": null } ] }
// inventory.committed
{ "reservation_id": "uuid", "reference": "ORD-…", "items": [ … ], "committed_at": "…" }
// inventory.commit_failed   (payment arrived after the hold expired and the stock was sold: refund and cancel)
{ "reference": "ORD-…", "reason": "…", "items": [ { "sku": "…", "requested": 1, "available": 0 } ] }
// inventory.stock_level_changed   (when in_stock or low_stock flips, or on every change while available <= LOW_STOCK_THRESHOLD)
{ "sku": "…", "available": 4, "in_stock": true, "low_stock": true, "at": "…" }
// inventory.low_stock
{ "sku": "…", "product_name": "…", "warehouse_code": "DHK-01", "available": 4, "threshold": 10 }

// flash_sale.started
{ "sale_id": 12, "sku": "…", "title": "…", "sale_price_minor": 32900, "currency": "BDT",
  "allocated": 50, "per_user_limit": 1, "starts_at": "…", "ends_at": "…" }
// flash_sale.stock_changed
{ "sale_id": 12, "sku": "…", "allocated": 50, "remaining": 17, "held": 9, "sold": 24,
  "status": "LIVE" | "PAUSED" | "SOLD_OUT" | "ENDED", "at": "…" }
// flash_sale.ended
{ "sale_id": 12, "sku": "…", "sold": 50, "returned_to_stock": 0, "reason": "sold_out" | "time_up" | "cancelled", "ended_at": "…" }

// payment.initiated | payment.succeeded | payment.failed
{
  "payment_ref": "PAY-20261231-9F3K2Q", "order_number": "…", "user_id": 42, "email": "…",
  "provider": "cod" | "bkash" | "sslcommerz" | "stripe", "provider_reference": "…" | null,
  "status": "PENDING" | "AUTHORIZED" | "CAPTURED" | "FAILED",
  "captured": false,                      // succeeded: true for online capture, false for COD (cash on delivery)
  "amount_minor": 89900, "currency": "BDT",
  "reason_code": null,                    // failed: "declined" | "expired" | "cancelled" | "provider_error" | "risk"
  "reason": null, "paid_at": null, "expires_at": "…"
}
// payment.refunded
{ "payment_ref": "…", "order_number": "…", "user_id": 42, "provider": "…", "refund_ref": "RFD-…",
  "amount_minor": 89900, "currency": "BDT", "full": true, "reason": "…", "refunded_at": "…" }
// payment.cod_collected
{ "payment_ref": "…", "order_number": "…", "amount_minor": 89900, "currency": "BDT", "collected_at": "…" }
// payment.webhook_received   (internal to payment-service; the raw payload stays in payment_db)
{ "webhook_event_id": 991, "provider": "bkash", "provider_event_id": "…" }

// activity.tracked   (best-effort batches from the storefront; no outbox)
{ "anonymous_id": "uuid", "user_id": 42 | null, "session_id": "uuid",
  "events": [ { "type": "page_view" | "product_view" | "search" | "add_to_cart_click" | "flash_sale_view" | "flash_reserve_click" | "checkout_started",
                "at": "…", "path": "/p/miniket-rice", "sku": null, "query": null, "sale_id": null, "props": {} } ] }
```

## 6. RabbitMQ topology

Declared at boot from `infra/rabbitmq/definitions.json` **and** idempotently by each consumer on start. Both must use exactly these arguments, or RabbitMQ answers `PRECONDITION_FAILED`.

| Exchange | Type | Purpose |
| --- | --- | --- |
| `ecommerce.events` | topic, durable | All domain events. Policy `events-ae` sets alternate exchange `ecommerce.unrouted`. |
| `ecommerce.dlx` | direct, durable | Dead letters, routed by `<queue>.dlq`. |
| `ecommerce.unrouted` | fanout, durable | Events no queue is bound to; kept in `ecommerce.unrouted` (max 10 000, for inspection). |

Per consuming queue `Q`:

| Queue | Arguments |
| --- | --- |
| `Q` | `x-queue-type: quorum`, `x-dead-letter-exchange: ecommerce.dlx`, `x-dead-letter-routing-key: Q.dlq` |
| `Q.retry` | `x-queue-type: classic`, `x-dead-letter-exchange: ""` (default), `x-dead-letter-routing-key: Q` |
| `Q.dlq` | `x-queue-type: quorum`; bound to `ecommerce.dlx` with key `Q.dlq` |

| Queue | Consumer | Bindings (routing keys on `ecommerce.events`) |
| --- | --- | --- |
| `catalog.search-sync` | catalog-worker | `product.created`, `product.updated`, `product.deleted`, `inventory.stock_level_changed`, `flash_sale.started`, `flash_sale.ended` |
| `catalog.cache-invalidation` | catalog-worker | `product.updated`, `product.deleted` |
| `cart-order.events` | cart-order-worker | `product.created`, `product.updated`, `product.deleted`, `inventory.reserved`, `inventory.reservation_failed`, `inventory.released`, `inventory.commit_failed`, `payment.initiated`, `payment.succeeded`, `payment.failed`, `payment.refunded` |
| `inventory.events` | inventory-worker | `product.created`, `product.updated`, `product.deleted`, `order.created`, `order.cancelled`, `order.status_changed`, `payment.succeeded`, `payment.failed` |
| `payment.events` | payment-worker | `order.created`, `order.cancelled`, `order.status_changed`, `inventory.reserved`, `inventory.reservation_failed`, `inventory.commit_failed` |
| `payment.webhooks` | payment-worker | `payment.webhook_received` |
| `notification.events` | notification-worker | `user.registered`, `user.logged_in`, `user.banned`, `user.sessions_revoked`, `security.ip_banned`, `cart.updated`, `cart.abandoned`, `order.created`, `order.confirmed`, `order.status_changed`, `order.cancelled`, `payment.succeeded`, `payment.failed`, `payment.refunded`, `inventory.low_stock`, `flash_sale.started` |
| `realtime.events` | realtime-service | `order.created`, `order.confirmed`, `order.status_changed`, `order.cancelled`, `payment.succeeded`, `payment.failed`, `payment.refunded`, `flash_sale.started`, `flash_sale.stock_changed`, `flash_sale.ended`, `inventory.stock_level_changed`, `product.price_dropped`, `user.sessions_revoked` |
| `analytics.lake` | lake-ingestor | `#` |

Consumers use `prefetch` 10–50, manual acks, and one channel per queue.

## 7. Sagas and state machines

### 7.1 Checkout (choreography with a synchronous reservation)

```text
customer ─POST /checkout (Idempotency-Key)─▶ cart-order-service
   1. claim idempotency key (MySQL unique (user_id, key))
   2. re-price the cart from the catalogue projection (+ coupon); 409 PRICE_CHANGED if expected_total_minor differs
   3. POST inventory /internal/reservations {reference: order_number, items, ttl 600 s}   ◀── circuit breaker, 2 s timeout
        201 → stock_status RESERVED          409 → 409 INSUFFICIENT_STOCK to the customer (nothing created)
        breaker open / timeout → regular items: stock_status UNCONFIRMED (inventory reserves later from order.created)
                                 any flash-sale item: 503 (flash stock is never sold without its hold)
   4. one MySQL transaction: order PENDING + items + history + outbox order.created + idempotency key completed
   5. if step 4 fails after step 3: DELETE /internal/reservations/{reference} (the TTL is the safety net)

order.created ─┬─▶ inventory:    RESERVED → attach the hold to the order, extend to ORDER_PAYMENT_WINDOW_SECONDS (900)
               │                 UNCONFIRMED → reserve now → inventory.reserved | inventory.reservation_failed
               ├─▶ payment:      cod → AUTHORIZED, ledger entry, payment.succeeded (captured: false)
               │                 online → PENDING, payment.initiated (UNCONFIRMED orders wait for inventory.reserved)
               ├─▶ notification: "We have your order"            ├─▶ realtime: push to user:{id}
               └─▶ analytics

customer pays ─▶ provider ─▶ signed webhook ─▶ payment-service (verify, store, ack 200) ─▶ payment.webhook_received ─▶ worker
   payment.succeeded ─┬─▶ cart-order:  PENDING → CONFIRMED, order.confirmed
                      ├─▶ inventory:   commit (Redlock + SELECT … FOR UPDATE): reserved → committed, inventory.committed
                      │                hold already expired and stock gone → inventory.commit_failed
                      └─▶ notification, realtime
   payment.failed ────┬─▶ cart-order:  PENDING → FAILED, order.cancelled (reason payment_failed)
                      ├─▶ inventory:   release the hold, inventory.released
                      └─▶ notification, realtime
   inventory.commit_failed ─▶ payment: refund → payment.refunded;  cart-order: FAILED, order.cancelled (commit_failed)
   inventory.reservation_failed ─▶ cart-order: FAILED, order.cancelled (stock_unavailable); payment: cancel PENDING payment
```

Safety nets: holds expire after `RESERVATION_TTL_SECONDS` (600) unless attached to an order; online payments left `PENDING` expire after `PAYMENT_TTL_MINUTES` (15) with `payment.failed` (`reason_code: expired`); the inventory scheduler releases expired holds every 5 s.

### 7.2 Order status machine (cart-order-service)

```text
PENDING          → CONFIRMED | CANCELLED | FAILED
CONFIRMED        → PACKED | CANCELLED
PACKED           → SHIPPED | CANCELLED
SHIPPED          → OUT_FOR_DELIVERY | DELIVERED
OUT_FOR_DELIVERY → DELIVERED
CANCELLED, FAILED, DELIVERED: final
```

`→ CONFIRMED` publishes `order.confirmed`; `→ CANCELLED | FAILED` publishes `order.cancelled`; any other move publishes `order.status_changed`. Cancelling after `CONFIRMED` sets `refund_required: true`; inventory restocks committed units, payment refunds.

### 7.3 Stock buckets (inventory-service, per SKU and warehouse)

`available = on_hand − reserved − committed − allocated`, enforced by `CHECK (available >= 0)` and non-negative checks on every bucket, so the database itself cannot oversell.

| Movement | on_hand | reserved | committed | allocated |
| --- | --- | --- | --- | --- |
| RECEIVE / ADJUST | ± q | | | |
| RESERVE (checkout hold) | | + q | | |
| RELEASE | | − q | | |
| COMMIT (payment succeeded) | | − q | + q | |
| SHIP (order shipped) | − q | | − q | |
| RESTOCK (cancelled after commit) | | | − q | |
| FLASH_ALLOCATE / FLASH_DEALLOCATE | | | | ± q |
| FLASH_RESERVE / FLASH_RELEASE | | ± q | | ∓ q |

Every movement is an immutable row in `stock_movements` (UPDATE and DELETE are refused by a trigger).

### 7.4 Flash sales

```text
admin creates sale ─▶ PG: allocate N units (FLASH_ALLOCATE) ─▶ Redis: inv:fs:{id}:stock = N, meta
customer ─POST /flash-sales/{id}/reservations─▶ Redis Lua (atomic):
     reclaim expired holds → check LIVE + time window → per-customer limit → stock ≥ q → decrement, record hold
   success → PG transaction: UPDATE flash_sales SET remaining = remaining − q (CHECK remaining >= 0),
             reservation HELD + FLASH_RESERVE movement + outbox flash_sale.stock_changed
             (if PG refuses: Lua release, 409 SOLD_OUT; a Redis/PG mismatch is logged and counted)
   failure → 409 SOLD_OUT | 409 SALE_NOT_ACTIVE | 422 PURCHASE_LIMIT_EXCEEDED — PostgreSQL is not touched
Redis unreachable → same reservation through PostgreSQL only: SELECT … FROM flash_sales WHERE id = ? FOR UPDATE
                    (lock_timeout 2 s → 503 when the queue is too long); a reconcile under Redlock rebuilds Redis afterwards
```

## 8. Public API

All bodies are JSON. "Auth" column: `—` public, `opt` token optional, `user` any signed-in user, or a list of roles. `admin` is always allowed.

### 8.1 auth-service

| Method & path | Auth | Request → response |
| --- | --- | --- |
| `POST /api/v1/auth/register` | — | `{name, email, password, phone?}` → 201 `AuthResponse` + refresh cookie. Password: ≥ 10 characters with a letter and a number; checked against a common-password list. |
| `POST /api/v1/auth/login` | — | `{email, password}` → 200 `AuthResponse` + cookie. 401 `INVALID_CREDENTIALS`; 423 `ACCOUNT_LOCKED` after 5 failures in 15 min; 403 `ACCOUNT_SUSPENDED`. ≥ `LOGIN_IP_FAILURE_THRESHOLD` (20) failures from one IP in 10 min bans the IP for 30 min. |
| `POST /api/v1/auth/refresh` | cookie | → 200 `AuthResponse` with a rotated cookie (see §3) |
| `POST /api/v1/auth/logout` | user | blocklists the token's `jti`, revokes this device's family, clears the cookie → `{message}` |
| `POST /api/v1/auth/logout-all` | user | → `{message}` |
| `GET /api/v1/auth/me` | user | → `{user: User}` |
| `GET /api/v1/auth/sessions` | user | → `{data: [{family_id, created_at, last_used_at, user_agent, ip, current}]}` |
| `DELETE /api/v1/auth/sessions/{familyId}` | user | → 204 |
| `GET /api/v1/account/addresses` | user | → `{data: Address[]}` |
| `POST /api/v1/account/addresses` | user | `Address` without id → 201 `{data: Address}` |
| `DELETE /api/v1/account/addresses/{id}` | user | → 204 |
| `GET /api/v1/admin/users?q=&role=&page=&per_page=` | admin, support_agent | → `{data: User[], meta}` |
| `PUT /api/v1/admin/users/{id}/roles` | admin | `{roles: string[]}` → `{user}` (revokes the user's sessions) |
| `POST /api/v1/admin/users/{id}/ban` | admin | `{banned: bool, reason?}` → `{user}` |
| `GET /api/v1/admin/security/ip-bans` | admin | → `{data: [{ip, reason, source, banned_at, expires_at}]}` |
| `POST /api/v1/admin/security/ip-bans` | admin | `{ip, ttl_seconds, reason}` → 201 |
| `DELETE /api/v1/admin/security/ip-bans/{ip}` | admin | → 204 |
| `GET /.well-known/jwks.json` | — | JWKS |

```jsonc
// User
{ "id": 42, "name": "Rahima Akter", "email": "…", "phone": "+8801712345678", "roles": ["customer"],
  "is_banned": false, "created_at": "…" }
// AuthResponse
{ "user": User, "access_token": "…", "token_type": "Bearer", "expires_in": 900 }
// Address
{ "id": 3, "label": "Home", "recipient_name": "…", "phone": "…", "line1": "…", "line2": null, "area": "Dhanmondi",
  "city": "Dhaka", "postal_code": "1205", "country": "BD", "is_default": true }
```

### 8.2 catalog-service

| Method & path | Auth | Response |
| --- | --- | --- |
| `GET /api/v1/catalog/search` | — | Query `q, category (slug, includes descendants), brand (comma list), min_price_minor, max_price_minor, in_stock=1, flash=1, sort=relevance\|price_asc\|price_desc\|newest\|popular, page, per_page (≤ 60)` → `{data: ProductSummary[], meta, facets: {brands: [{value, count}], categories: [{slug, name, count}], price_ranges: [{key, from_minor, to_minor, count}], units: [{value, count}]}, engine: "elasticsearch" \| "mongodb", degraded: bool, did_you_mean: string\|null, took_ms}`. Typo-tolerant (`fuzziness: AUTO`). Falls back to MongoDB when the Elasticsearch circuit is open (`degraded: true`). |
| `GET /api/v1/catalog/suggest?q=&limit=8` | — | → `{data: [{text, type: "product"\|"brand"\|"category", slug}]}` (prefix + fuzzy) |
| `GET /api/v1/catalog/products/{slug}` | — | → `{data: ProductDetail}`; Redis cache-aside with a mutex and null caching |
| `GET /api/v1/catalog/categories` | — | → `{data: CategoryTree[]}` |
| `POST /api/v1/admin/catalog/products` | catalog_manager | `ProductInput` → 201 `{data: ProductDetail}` |
| `PATCH /api/v1/admin/catalog/products/{id}` | catalog_manager | partial `ProductInput` → `{data}` |
| `DELETE /api/v1/admin/catalog/products/{id}` | catalog_manager | → 204 (archives; publishes `product.deleted`) |
| `POST /api/v1/admin/catalog/reindex` | catalog_manager | → 202 `{index}`: builds a new versioned index, then swaps the `products` alias |
| `POST /graphql` (and `GET` for cached queries) | opt | GraphQL aggregator, schema in [`contracts/graphql/schema.graphql`](../contracts/graphql/schema.graphql). Depth ≤ 8, complexity ≤ 1000, introspection off in production. |

```jsonc
// ProductSummary
{ "id": "6773a1…", "slug": "miniket-rice", "name": "Miniket Rice", "brand": "Chashi",
  "category": { "slug": "rice", "name": "Rice" }, "image_url": null, "icon": "pot",
  "unit_label": "5 kg", "default_sku": "GRC-RICE-MINIKET-5KG",
  "price": { "currency": "BDT", "amount_minor": 39000, "compare_at_minor": 42000, "usd_minor": 325 },
  "in_stock": true, "on_flash_sale": false, "rating": { "average": 4.6, "count": 182 }, "badges": ["bestseller"] }
// ProductDetail = ProductSummary + 
{ "description": "…", "attributes": { "origin": "Naogaon", "grain": "medium" },
  "images": [ { "url": "…", "alt": "…" } ], "breadcrumbs": [ { "slug": "groceries", "name": "Groceries" }, … ],
  "variants": [ { "sku": "…", "title": "5 kg", "unit": "kg", "unit_value": 5, "attributes": { "size": "5 kg" },
                  "prices": { "BDT": { "amount_minor": 39000, "compare_at_minor": 42000 }, "USD": { "amount_minor": 325, "compare_at_minor": 350 } },
                  "is_active": true } ] }
```

Live stock is **not** part of the REST product document (so it stays cacheable). Ask GraphQL (`Variant.stock`) or `GET /api/v1/inventory/stock`.

### 8.3 cart-order-service

Cart routes accept a token optionally. A guest cart is identified by the HTTP-only cookie `cart_token` (UUID, `Path=/api/v1/cart`, `SameSite=Lax`, 30 days), created on the first write.

| Method & path | Auth | Request → response |
| --- | --- | --- |
| `GET /api/v1/cart` | opt | → `{cart: Cart}` |
| `POST /api/v1/cart/items` | opt | `{sku, quantity (1..50)}` adds → `{cart}`. Checks stock through inventory (circuit breaker, 800 ms); when inventory is unavailable the line is added with `stock_verified: false`. |
| `PATCH /api/v1/cart/items/{sku}` | opt | `{quantity (0..50)}`, 0 removes → `{cart}` |
| `DELETE /api/v1/cart/items/{sku}` | opt | → `{cart}` |
| `POST /api/v1/cart/flash-items` | user | `{reservation_id}` adds the held flash-sale unit(s) at the sale price → `{cart}`; 409 `RESERVATION_INVALID` |
| `POST /api/v1/cart/coupon` | opt | `{code: string\|null}` → `{cart}` (an invalid code is explained in `pricing.coupon_error`, not an error) |
| `POST /api/v1/cart/merge` | user | merges the guest cart from the cookie → `{cart, notices: string[]}` |
| `POST /api/v1/checkout` | user | **`Idempotency-Key` required.** `{payment_method, shipping_address: Address-without-id, delivery_slot?, coupon_code?, notes?, expected_total_minor?}` → 201 `{order: Order, next_action: {type: "pay", payment_method}}`. Replays return the stored status and body with `Idempotency-Replayed: true`. 409 `INSUFFICIENT_STOCK` / `PRICE_CHANGED` / `IDEMPOTENCY_IN_PROGRESS`; 422 `IDEMPOTENCY_KEY_REUSED`; 503 when a flash-sale line cannot be confirmed. |
| `GET /api/v1/orders?page=` | user | → `{data: Order[], meta}` (own orders, newest first) |
| `GET /api/v1/orders/{orderNumber}` | owner, support_agent, ops_manager | → `{data: Order}` |
| `GET /api/v1/orders/{orderNumber}/tracking` | owner | → `{data: {order_number, status, stock_status, payment_status, timeline: [{status, at, note}]}}` (also the polling fallback) |
| `POST /api/v1/orders/{orderNumber}/cancel` | owner | `{reason?}` → `{data: Order}`; 409 once past `CONFIRMED` |
| `GET /api/v1/admin/orders?status=&q=&page=` | ops_manager, support_agent | → `{data: Order[], meta}` |
| `POST /api/v1/admin/orders/{orderNumber}/transition` | ops_manager | `{to, reason?, tracking?: {courier, tracking_number, eta}}` → `{data: Order}` |
| `GET/POST /api/v1/admin/coupons`, `PATCH /api/v1/admin/coupons/{code}` | ops_manager | coupon CRUD |

```jsonc
// Cart
{ "id": 7, "currency": "BDT", "item_count": 3, "free_shipping_threshold_minor": 200000,
  "items": [ { "sku": "…", "product_id": "…", "product_name": "…", "product_slug": "…", "variant_title": "5 kg",
               "image_url": null, "icon": "pot", "quantity": 2, "unit_price_minor": 39000, "compare_at_minor": 42000,
               "line_subtotal_minor": 78000, "discount_minor": 0, "tax_minor": 3900, "line_total_minor": 81900,
               "stock_verified": true, "available": 76,
               "flash": null | { "sale_id": 12, "reservation_id": "uuid", "expires_at": "…" } } ],
  "pricing": { "subtotal_minor": 78000, "discount_minor": 0, "tax_minor": 3900, "shipping_minor": 8000, "total_minor": 89900,
               "coupon": null | { "code": "WELCOME10", "type": "percent", "value": 10 }, "coupon_error": null },
  "warnings": [] }
// Order
{ "order_number": "ORD-20261231-7KQ2MX", "user_id": 42, "status": "PENDING", "stock_status": "RESERVED",
  "payment_status": "PENDING" | "AUTHORIZED" | "CAPTURED" | "FAILED" | "REFUNDED" | null,
  "payment_method": "bkash", "currency": "BDT",
  "subtotal_minor": 78000, "discount_minor": 0, "tax_minor": 3900, "shipping_minor": 8000, "total_minor": 89900, "refunded_minor": 0,
  "coupon_code": null, "shipping_address": { … }, "delivery_slot": null, "notes": null, "cancel_reason": null,
  "items": [ { "sku": "…", "product_name": "…", "variant_title": "…", "quantity": 2, "unit_price_minor": 39000,
               "line_total_minor": 81900, "flash_sale_id": null } ],
  "timeline": [ { "status": "PENDING", "at": "…", "note": "Order placed" } ],
  "created_at": "…", "updated_at": "…" }
```

Pricing: VAT 5 % on each discounted line, flat delivery ৳80 (8 000 poisha), free from a ৳2 000 spend after discount, one coupon at a time with the discount shared across lines in proportion.

### 8.4 inventory-service

| Method & path | Auth | Request → response |
| --- | --- | --- |
| `GET /api/v1/inventory/stock?skus=a,b` (≤ 100) | — | → `{data: [{sku, available, in_stock, low_stock}]}` (cached 1 s) |
| `GET /api/v1/flash-sales?status=live\|upcoming` | — | → `{data: FlashSale[]}` |
| `GET /api/v1/flash-sales/{id}` | — | → `{data: FlashSale}` (`remaining` read from Redis) |
| `POST /api/v1/flash-sales/{id}/reservations` | user | `{quantity: 1..per_user_limit}`, optional `Idempotency-Key` → 201 `{data: FlashReservation, remaining}`; 409 `SOLD_OUT` / `SALE_NOT_ACTIVE`; 422 `PURCHASE_LIMIT_EXCEEDED` |
| `DELETE /api/v1/flash-sales/reservations/{id}` | owner | releases the hold → 204 |
| `GET /api/v1/admin/warehouses`, `POST /api/v1/admin/warehouses` | ops_manager | warehouses |
| `GET /api/v1/admin/inventory/{sku}` | ops_manager | → per-warehouse buckets + last 50 movements |
| `POST /api/v1/admin/inventory/adjustments` | ops_manager | `{sku, warehouse_code, delta, reason}` → 201 movement |
| `POST /api/v1/admin/flash-sales` | ops_manager | `{sku, warehouse_code, title, quantity, sale_price_minor, starts_at, ends_at, per_user_limit}` → 201 `{data: FlashSale}` |
| `GET /api/v1/admin/flash-sales/{id}` | ops_manager | → `{data: FlashSale + {held, sold, redis_remaining, pg_remaining, oversold: bool, consistent: bool}}` |
| `POST /api/v1/admin/flash-sales/{id}/end` | ops_manager | ends early, returns unsold units → `{data}` |
| `POST /api/v1/admin/flash-sales/{id}/reconcile` | ops_manager | rebuilds Redis from PostgreSQL under Redlock → `{data}` |

```jsonc
// FlashSale
{ "id": 12, "sku": "…", "title": "Walton 43\" 4K Smart TV — Midnight Deal", "status": "LIVE",
  "sale_price_minor": 3299000, "regular_price_minor": null, "currency": "BDT",
  "allocated": 50, "remaining": 17, "per_user_limit": 1, "starts_at": "…", "ends_at": "…" }
// FlashReservation
{ "id": "uuid", "sale_id": 12, "sku": "…", "quantity": 1, "unit_price_minor": 3299000, "currency": "BDT",
  "status": "HELD", "expires_at": "…" }
```

### 8.5 payment-service

| Method & path | Auth | Request → response |
| --- | --- | --- |
| `POST /api/v1/payments/intents` | owner of the order | **`Idempotency-Key` required.** `{order_number, provider?}` → 201 `{data: Payment, next_action: {type: "redirect", url}}`. 409 `PAYMENT_NOT_READY` (with `Retry-After`) / `ALREADY_PAID`. |
| `GET /api/v1/payments/{paymentRef}` | owner | → `{data: Payment}` |
| `POST /api/v1/payments/sandbox/{paymentRef}/complete` | owner | `{outcome: "success" \| "failure"}` → 202. The sandbox provider sends a correctly signed webhook to the real webhook endpoint. |
| `POST /api/v1/payments/webhooks/stripe` | `Stripe-Signature: t=…,v1=…` | HMAC-SHA256 over `"{t}.{raw body}"`, 300 s replay window, several `v1` allowed (secret rotation) → 200 `{received: true}` |
| `POST /api/v1/payments/webhooks/bkash` | `X-BKash-Signature`, `X-BKash-Timestamp` | HMAC-SHA256 hex over `"{timestamp}.{raw body}"` with `BKASH_WEBHOOK_SECRET`, 300 s window → 200 |
| `POST /api/v1/payments/webhooks/sslcommerz` | form-encoded IPN | `verify_sign` = md5 over the `verify_key` fields plus `store_passwd = md5(SSLCOMMERZ_STORE_PASSWORD)`, sorted; **plus** `X-Signature: sha256=<hmac>` over the raw body with `SSLCOMMERZ_WEBHOOK_SECRET` → 200 |
| `GET /api/v1/admin/payments?order_number=&status=&page=` | finance_analyst, ops_manager | → `{data: Payment[], meta}` |
| `POST /api/v1/admin/payments/{paymentRef}/refund` | finance_analyst | `{amount_minor?, reason}` → `{data: Refund}` |
| `GET /api/v1/admin/ledger/accounts` | finance_analyst | → `{data: [{code, name, type, currency, balance_minor}]}` |
| `GET /api/v1/admin/ledger/transactions?order_number=&payment_ref=&page=` | finance_analyst | → `{data: [{id, type, payment_ref, order_number, occurred_at, entries: [{account, direction, amount_minor}]}], meta}` |

Webhooks are verified, stored in `webhook_events` (unique `(provider, provider_event_id)`), acknowledged with 200 at once, and processed by the worker from `payment.webhooks` (retry → DLQ). A duplicate delivery is acknowledged and ignored. A webhook for a payment that does not exist yet is still stored and acknowledged; the worker retries it until the payment appears or the message dead-letters.

Webhook bodies (sandbox providers follow the real providers' shapes; `payment_ref` is how we find the payment):

```jsonc
// Stripe: POST /api/v1/payments/webhooks/stripe   header  Stripe-Signature: t=1798700000,v1=<hex hmac>
{ "id": "evt_1QmX…", "type": "payment_intent.succeeded" | "payment_intent.payment_failed" | "charge.refunded",
  "created": 1798700000,
  "data": { "object": { "id": "pi_3QmX…", "amount": 89900, "currency": "bdt", "status": "succeeded",
                        "metadata": { "payment_ref": "PAY-20261231-9F3K2Q", "order_number": "ORD-…" },
                        "last_payment_error": null | { "code": "card_declined", "message": "Your card was declined." } } } }

// bKash: POST /api/v1/payments/webhooks/bkash   headers  X-BKash-Timestamp: 1798700000   X-BKash-Signature: <hex hmac of "{timestamp}.{body}">
{ "event_id": "bk_evt_…", "event_type": "payment.completed" | "payment.failed" | "payment.refunded",
  "payment_ref": "PAY-…", "trx_id": "BK8F2K9QX1", "payment_id": "TR0011…", "amount": "899.00", "currency": "BDT",
  "transaction_status": "Completed" | "Failed" | "Refunded", "reason": null, "occurred_at": "2026-12-31T10:05:00Z" }

// SSLCommerz IPN: POST /api/v1/payments/webhooks/sslcommerz   application/x-www-form-urlencoded   X-Signature: sha256=<hex hmac of body>
tran_id=PAY-…&val_id=2612311005…&amount=899.00&currency=BDT&status=VALID|FAILED|CANCELLED
&bank_tran_id=…&card_type=BKASH-BKash&store_id=haat_sandbox&tran_date=2026-12-31 16:05:00
&verify_key=amount,bank_tran_id,currency,status,store_id,tran_id,val_id&verify_sign=<md5>
```

`amount` must equal the payment's amount (decimal strings are converted to minor units exactly, never through floats); a mismatch is stored, refused for capture and alerted.

```jsonc
// Payment
{ "payment_ref": "PAY-…", "order_number": "…", "provider": "bkash", "status": "PENDING",
  "amount_minor": 89900, "currency": "BDT", "provider_reference": null, "paid_at": null, "expires_at": "…",
  "refunded_minor": 0 }
```

Ledger: immutable double-entry rows in minor units. Each `ledger_transactions` row has balanced `ledger_entries` (a deferred constraint trigger refuses an unbalanced transaction at commit); corrections are reversing transactions.

### 8.6 notification-service

| Method & path | Auth | Request → response |
| --- | --- | --- |
| `GET /api/v1/notifications?page_state=` | user | → `{data: [{id, type, title, body, data, read_at, created_at}], unread_count, next_page_state}` (Cassandra paging) |
| `POST /api/v1/notifications/{id}/read` | owner | → `{data}` |
| `POST /api/v1/notifications/read-all` | user | → `{unread_count: 0}` |
| `POST /api/v1/notifications/push-subscriptions` | user | `{type: "webpush" \| "fcm", endpoint?, keys?: {p256dh, auth}, token?}` → 201 |
| `POST /api/v1/activity/events` | opt | `{anonymous_id, session_id, events: [...] (≤ 50)}` → 202 |
| `GET /api/v1/account/activity?date=YYYY-MM-DD` | user | → `{data: [...]}` own audit trail and cart activity for a day |
| `GET /api/v1/admin/notifications/deliveries?user_id=&date=` | support_agent | → `{data: [{notification_id, channel, status, provider, attempts, error, created_at}]}` |

### 8.7 realtime-service (pull fallback)

| Method & path | Auth | Response |
| --- | --- | --- |
| `GET /api/v1/realtime/flash-sales/{saleId}` | — | → `{data: {sale_id, sku, remaining, allocated, status, updated_at}}` (Redis snapshot, survives inventory outages) |
| `GET /api/v1/realtime/stock?skus=a,b` | — | → `{data: [{sku, available, in_stock, low_stock, updated_at}]}` |
| `GET /api/v1/realtime/updates?cursor=` | user | → `{data: RealtimeEvent[], cursor}` (the user's stream; short-polling clients call it every 3–5 s) |

### 8.8 analytics-api

| Method & path | Auth | Response |
| --- | --- | --- |
| `GET /api/v1/admin/analytics/overview?from=&to=` | admin, finance_analyst | → `{data: {gmv_minor, orders, aov_minor, customers, by_day: [...]}}` |
| `GET /api/v1/admin/analytics/flash-sales` | admin, finance_analyst, ops_manager | → funnel per sale: views → reservation attempts → reservations → paid, with drop-off rates |
| `GET /api/v1/admin/analytics/cohorts` | admin, finance_analyst | → monthly cohort retention matrix |
| `GET /api/v1/admin/analytics/inventory-turnover` | admin, ops_manager | → turnover and days of cover per SKU and warehouse |
| `GET /api/v1/admin/analytics/freshness` | admin | → last successful DAG run and data watermark per table |

## 9. Internal API

| Callee | Method & path | Response |
| --- | --- | --- |
| auth | `GET /internal/users/{id}` · `GET /internal/users?ids=1,2` | `{data: User}` · `{data: User[]}` |
| catalog | `GET /internal/variants?skus=a,b` (≤ 200) | `{data: [{sku, product_id, product_name, slug, variant_title, unit, unit_value, prices, compare_at_prices, image_url, icon, is_active, status}]}`; unknown SKUs are left out |
| catalog | `GET /internal/variants?page=&per_page=500` | every active variant, paged (seeders and reconciliation) |
| inventory | `GET /internal/stock?skus=a,b` | `{data: [{sku, available, in_stock, low_stock, flash_sale: null \| {sale_id, sale_price_minor, remaining, ends_at}}]}` |
| inventory | `POST /internal/reservations` | `{reference, user_id, delivery_city?, ttl_seconds?, items: [{sku, quantity, flash_reservation_id?}]}` → 201 `{data: {reservation_id, reference, status: "HELD", expires_at, lines: [{sku, warehouse_code, quantity, flash_sale_id, unit_price_minor}]}}` \| 409 `INSUFFICIENT_STOCK` \| 409 `RESERVATION_INVALID`. **Idempotent on `reference`.** |
| inventory | `DELETE /internal/reservations/{reference}` | releases (idempotent) → 204 |
| inventory | `GET /internal/flash-reservations/{id}?user_id=` | `{data: FlashReservation + {user_id}}`, 404 when unknown |
| inventory | `GET /internal/flash-sales?status=live\|upcoming&skus=` | `{data: FlashSale[]}` (catalog GraphQL; cache 2 s) |
| cart-order | `GET /internal/orders/{orderNumber}` | `{data: Order}` (payment-service uses it when `order.created` has not arrived yet) |

Callers wrap internal calls in a circuit breaker with a timeout, propagate `X-Correlation-ID`, and retry only idempotent requests (GET, and `POST /internal/reservations` thanks to `reference`).

## 10. Realtime protocol

Socket.io v4 at `/socket.io` through the gateway, **WebSocket transport only** (so replicas need no sticky sessions; the client falls back to REST short-polling, §8.7). Handshake: `io(origin, { path: "/socket.io", transports: ["websocket"], auth: { token: "<access token>" | undefined } })`. Anonymous sockets may join public rooms only.

| Room | Who joins | Events |
| --- | --- | --- |
| `user:{id}` | joined automatically from the token's `sub` | `order.updated`, `payment.updated`, `session.revoked` |
| `flash-sale:{saleId}` | client `subscribe` | `flash_sale.stock`, `flash_sale.status` |
| `product:{sku}` | client `subscribe` | `stock.updated`, `price.dropped` |

Client → server: `subscribe` `{rooms: string[]}` (≤ 50, public rooms only) ack `{ok, joined}`; `unsubscribe`; `resume` `{cursor}` replays missed `user:{id}` events from the Redis stream (kept for 24 h, max 200 per user).

Every server event carries `{event_id, cursor, type, at, data}`; clients drop duplicates by `event_id`. On `user.sessions_revoked` the server emits `session.revoked` and disconnects that user's sockets. Each instance consumes `realtime.events` as a competing consumer and broadcasts through the Redis adapter, so every replica's sockets receive every event exactly once per room.

## 11. Redis keyspaces

One Redis in development (`redis:6379`, AOF on, `requirepass`). Production splits it in three: **edge** (gateway, auth, realtime), **cache** (catalog, cart-order) and **inventory** (flash-sale counters and Redlock, with persistence). Every key is prefixed by its owner:

| Prefix | Owner | Contents |
| --- | --- | --- |
| `gw:rl:{policy}:{subject}` | api-gateway | token bucket hash `{tokens, ts}` |
| `gw:abuse:{ip}` | api-gateway | 429 counter (auto-ban) |
| `security:ipban:*` | edge security | §3 |
| `auth:bl:*`, `auth:refresh-grace:*`, `auth:login-fail:ip:*` | auth-service | §3 |
| `catalog:product:{slug}`, `catalog:lock:*`, `catalog:bloom:*`, `catalog:search:*` | catalog-service | cache, mutexes, Bloom filter bitmaps |
| `rt:*`, `socket.io#*` | realtime-service | snapshots, user streams, dedupe, adapter channels |
| `co:*` | cart-order-service | Laravel cache (circuit breaker state), idempotency fast path |
| `inv:fs:{saleId}:*`, `inv:lock:*`, `inv:idem:*` | inventory-service | flash-sale counters and holds, Redlock keys, reservation idempotency |
| `notif:*` | notification-service | cache, circuit breakers, rate limits per channel |
| `metrics:*` | each Laravel service | Prometheus counters (promphp Redis storage) |

## 12. Resilience settings

| Caller → callee | Breaker | Timeout | Fallback |
| --- | --- | --- | --- |
| api-gateway → each upstream | opossum per upstream: 50 % errors over 10 s, ≥ 20 requests, 10 s half-open | 10 s (catalog 3 s) | 503 `SERVICE_UNAVAILABLE` JSON with `Retry-After` |
| catalog → Elasticsearch | opossum: 50 % over 10 s, ≥ 10 requests, 15 s | 1 s | MongoDB search (`degraded: true`), then last cached result |
| catalog → inventory `/internal/stock`, `/internal/flash-sales` | opossum | 300 ms | `stock: null` (`stockStatus: UNKNOWN`) — partial GraphQL data, never an error |
| cart-order → inventory (stock check) | Redis-backed breaker: 5 failures in 30 s, open 20 s, doubling to 5 min on repeated trips | 800 ms | line added with `stock_verified: false` |
| cart-order → inventory (reserve) | same breaker | 2 s | regular items: `UNCONFIRMED`, reserved later; flash items: 503 |
| cart-order → catalog `/internal/variants` | Redis-backed breaker | 1 s | projection only; unknown SKU → 422 |
| payment → provider APIs | breaker per provider | 5 s | 503 "{provider} is not responding, please choose another method" |
| notification → SMTP / SMS / push | breaker per channel and provider | 5 s | SMS: secondary gateway, then retry queue; e-mail and push: retry, then DLQ |

Clients retry with exponential back-off and full jitter, and only for idempotent requests or with an `Idempotency-Key`.
