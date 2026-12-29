# API reference (v1)

Base path: `/api/v1`. JSON in, JSON out (send `Accept: application/json`).

- **Auth:** `Authorization: Bearer <access_token>`. Access tokens last 15 minutes. `POST /auth/refresh` uses the HTTP-only `ecom_refresh_token` cookie and returns a new access token (send `withCredentials`).
- **Errors:** `{"message": "..."}`. Validation errors add `"errors": {field: [..]}` (422).
- **Rate limits:** every response has `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset`. A 429 also has `Retry-After`. Limits are per user when signed in, otherwise per IP.
- **Tracing:** send `X-Request-ID` to correlate with server logs; it is echoed back. One is generated if you leave it out.

## Auth

| Method | Path | Auth | Limit | Notes |
| --- | --- | --- | --- | --- |
| POST | `/auth/register` | — | 10/min | `name, email, password, password_confirmation, phone?`. Merges the guest cart |
| POST | `/auth/login` | — | 10/min | `email, password`. Sets the refresh cookie, merges the guest cart |
| POST | `/auth/refresh` | cookie | 30/min | Rotates the refresh token. Reusing an old one revokes every session |
| POST | `/auth/logout` | JWT | | Blocklists the access token, revokes the refresh token |
| POST | `/auth/logout-all` | JWT | | Revokes every session of this user |
| GET | `/auth/me` | JWT | | Profile + roles |

## Catalogue (public)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/catalog/home` | Featured products, flash deals, departments |
| GET | `/catalog/categories` | Category tree |
| GET | `/catalog/products` | `q, category, brand (comma list), min_price, max_price, sort (relevance\|price_asc\|price_desc\|newest\|name), page, per_page ≤ 60`. Response `engine` is `elasticsearch` or `mongodb` (fallback) |
| GET | `/catalog/products/{slug}` | Product + variants + stock |
| GET | `/catalog/products/{slug}/related` | Same category |
| GET | `/catalog/products/{slug}/similar` | Nearest products by embedding (Elasticsearch kNN, MongoDB fallback). `engine` is `elasticsearch`, `mongodb`, or `none` when the product has no embedding |
| POST | `/catalog/semantic-search` | `embedding: number[1536]` (not all zeros), `limit? (1–50)`. Rate limit 30/min |

## Inventory

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/inventory/variants/{variantId}` | Stock across warehouses |
| POST | `/flash-sales/variants/{variantId}/reserve` | Atomic reservation (Redis Lua), limit 5/min |

## Cart (guest cookie or JWT)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/cart` | Lines, totals, VAT, delivery fee, coupon |
| POST | `/cart/items` | `product_variant_id, quantity` |
| PATCH | `/cart/items/{variantId}` | `quantity` (1–50) |
| DELETE | `/cart/items/{variantId}` | |
| POST | `/cart/coupon` | `coupon_code` |

## Checkout & orders (JWT)

| Method | Path | Notes |
| --- | --- | --- |
| POST | `/checkout` | **Requires `Idempotency-Key`** (unique per attempt). `payment_method (cod\|stripe\|bkash\|sslcommerz), shipping_address{...}, coupon_code?, notes?`. A replay returns the original response with `Idempotency-Replayed: true`. Limit 10/min |
| GET | `/orders` | Your orders |
| GET | `/orders/{orderNumber}` | One order with shipments and history |

## Payment webhooks (server to server)

`POST /payments/webhooks/{stripe|bkash|sslcommerz}`, with header `X-Webhook-Signature: hex(HMAC-SHA256(raw body, secret))`. Body: `order_number, status, provider_reference?`. Success statuses: `succeeded, paid, captured, completed`. Failure statuses: `failed, cancelled, declined` (case-insensitive). Retries and out-of-order deliveries are safe: once captured, later events are ignored. An invalid or missing signature returns 401.

## Admin (JWT + role)

| Method | Path | Roles |
| --- | --- | --- |
| GET/POST | `/admin/catalog/products` | Super Admin, Catalog Manager |
| PATCH | `/admin/catalog/products/{id}` | 〃 Sending `variants` replaces the list; a variant keeps its id while its SKU is unchanged. A SKU used by another product returns 422 |
| POST | `/admin/catalog/products/{id}/embedding` | 〃 |
| POST | `/admin/catalog/reindex` | 〃 |
| GET | `/admin/orders` | Super Admin, Order/Warehouse Manager, Support Agent |
| POST | `/admin/orders/{id}/transition` | 〃 (`status, reason?`) |
| POST | `/admin/orders/{id}/refund` | 〃 (`order_item_id, quantity, reason?`) |
| GET | `/admin/analytics/dashboard` | Super Admin, Finance/Analytics Viewer |
| GET | `/admin/users` | Super Admin |
| POST | `/admin/users/{id}/roles` | Super Admin (revokes the user's sessions) |
| POST | `/admin/users/{id}/ban` | Super Admin (revokes the user's sessions) |
| GET/POST | `/admin/coupons` | Super Admin |

## Operational endpoints (outside `/api/v1`)

| Path | Purpose |
| --- | --- |
| `GET /up` | Liveness |
| `GET /health/ready` | Readiness: databases, cache, Redis. 200 or 503 |
| `GET /metrics` | Prometheus. Private networks only; bearer token if `METRICS_BEARER_TOKEN` is set |
