# Backend Resilience & System Design Lab

A monorepo containing two consolidated applications — **Laravel** (`laravel-app/`) and **Express.js** (`express-api/`) — demonstrating production-patterned backend design concepts:

1. **Circuit Breaker Pattern** (Laravel calling Express with sliding-window failure tracking and graceful fallbacks)
2. **URL Shortener** (Base62 token-range allocation, caching with negative cache & stampede protection, lazy expiry, async analytics)
3. **Token Bucket Rate Limiter** (atomic Redis Lua script using Redis `TIME`, cache/in-memory fallbacks, `X-RateLimit-*` & `Retry-After` headers, fail-open mode)

## Repository Structure

```text
.
├── laravel-app/          # Single Laravel app (Circuit Breaker + URL Shortener + Token Bucket Rate Limiter + Docker)
├── express-api/          # Single Express.js app (Circuit Breaker demo API + URL Shortener + Token Bucket Rate Limiter + Docker)
└── README.md             # This overview
```

> Previously `laravel-url-shortener/` and `express-url-shortener/` existed as separate folders. They have been merged into `laravel-app/` and `express-api/` respectively so there is one Laravel application and one Express application.

## Architecture Overview

```mermaid
flowchart LR
    Client["Client / curl / Browser"]
    subgraph Laravel["laravel-app (PHP 8.3/8.4, Laravel)"]
        TB1["TokenBucketMiddleware\n(Redis Lua / Cache)"]
        Demo["DemoController\n(/demo/*)"]
        CB["CircuitBreaker +\nExpressClient"]
        US1["UrlShortenerController\n(/api/v1/urls, /{code})"]
        Q["RecordUrlClickJob\n(Async Queue)"]
    end
    subgraph Express["express-api (Node.js, Express)"]
        TB2["TokenBucketLimiter\n(In-Memory / Redis Lua)"]
        API["Demo Endpoints\n(/products, /unstable, /slow, /admin/*)"]
        US2["URL Shortener\n(Base62, L1 LRU, Single-Flight)"]
    end
    Redis[("Redis\n(Rate Limits, Cache,\nLocks, Queue, ID Blocks)")]
    DB[("PostgreSQL / SQLite\n(short_urls, click_events)")]

    Client --> TB1
    TB1 --> Demo --> CB --> API
    TB1 --> US1 --> Q
    TB1 --> Redis
    US1 --> Redis
    US1 --> DB
    Q --> DB

    Client --> TB2
    TB2 --> API
    TB2 --> US2
```

---

## What Has Been Built

### 1. Merged Applications
- Merged `laravel-url-shortener` into `laravel-app` (wired `routes/api.php` in `bootstrap/app.php`, placed catch-all `/{shortCode}` route last in `routes/web.php`, scheduled `urls:prune-expired` hourly in `routes/console.php`, added `demo` and `up` to reserved aliases, and brought over the Dockerfile, `docker-compose.yml`, and Nginx config).
- Merged `express-url-shortener` into `express-api` (combined routes into `src/server.js`, placed `GET /:shortCode` last, added `products`, `unstable`, `slow`, and `demo` to reserved aliases, copied `schema.sql` and adapted `Dockerfile`).
- Removed the duplicate `laravel-url-shortener/` and `express-url-shortener/` directories.

### 2. Circuit Breaker Pattern
- **Laravel** (`laravel-app/app/Services/CircuitBreaker/` & `ExpressClient.php`):
  - Cache-backed circuit breaker with **Closed**, **Open**, and **Half-Open** states.
  - Sliding failure window (failures age out individually; successes do not wipe recent failures).
  - Counts network errors, timeouts, and `5xx` responses as failures; ignores `4xx` responses.
  - Returns a `503` degraded fallback immediately while open, then sends a single trial probe after cool-down.
- **Express** (`express-api/src/server.js`):
  - `/products` (healthy JSON), `/unstable` (~70% HTTP 500), `/slow` (5s delay vs Laravel's 3s timeout), `/admin/down` & `/admin/up` (toggle `503` globally except `/health` and `/admin/*`).

### 3. URL Shortener (Laravel + Express)
- **Base62 Token-Range Allocator** with reversible modular affine scrambling for non-sequential 7-character codes (Redis `INCRBY` blocks in Laravel; in-memory block allocator in Express).
- **Input Validation**: `http://` / `https://` allowlist (blocks `javascript:`, `data:`, `file:`), max URL length 2048, custom alias format & reserved keyword list.
- **Cache-Aside & Protection**: TTL caching, **negative caching** (5 min) to absorb 404 floods, and **single-flight coalescing / atomic cache lock** to prevent cache stampedes on hot-key expiry.
- **HTTP `302` Redirects** with lazy expiration (`410 Gone` + cleanup) and blocked link check (`403`).
- **Async Click Analytics**: off the redirect critical path (`RecordUrlClickJob` -> `url_click_events` in Laravel; `EventEmitter` + `setImmediate` in Express).
- **Cleanup**: `php artisan urls:prune-expired` chunked hourly command in Laravel.
- **SQL Schema & Docker**: `laravel-app/docker-compose.yml` (PHP-FPM, Nginx, Queue Worker, Scheduler, PostgreSQL 16, Redis 7) and `express-api/schema.sql`.

### 4. Token Bucket Rate Limiter (Redis + Lua)
- **Laravel**:
  - `config/rate_limiter.php`: driver (`redis` | `cache`), Redis connection, key prefix, `fail_open`, and named presets (`url_create`, `url_analytics`, `url_delete`, `url_redirect`, `demo`).
  - `app/Services/RateLimiter/TokenBucketRateLimiter.php`: atomic Redis **Lua script** using Redis's `TIME` command so all nodes share a single clock (returns integer milliseconds to avoid RESP2 float truncation), plus a `Cache::lock()` fallback driver for local development and tests without Redis.
  - `app/Services/RateLimiter/TokenBucketResult.php`: DTO emitting standard headers (`X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`, and `Retry-After` on `429`).
  - `app/Http/Middleware/TokenBucketMiddleware.php`: registered as `token_bucket` middleware alias in `bootstrap/app.php` and applied to all URL shortener routes and `/demo/rate-limit`.
- **Express**:
  - `express-api/src/rateLimiter.js`: exports `TOKEN_BUCKET_LUA`, `InMemoryTokenBucketStore`, `RedisTokenBucketStore` (compatible with both `node-redis` v4 and `ioredis`), and `createTokenBucketLimiter` middleware.
  - Replaced the previous sliding-window limiter on URL shortener routes and added `GET /demo/rate-limit` (capacity `5`, refills `0.5` tokens/sec).

---

## Endpoints Reference

### Express (`http://localhost:3000`)

| Method & Path | Description |
|---|---|
| `GET /health` | Always OK; returns `forceDown`, timestamp, cache & URL counts |
| `GET /products` | Normal JSON response |
| `GET /unstable` | Returns HTTP `500` ~70% of the time |
| `GET /slow` | Sleeps 5s before responding |
| `GET /admin/down` | Forces `503` on non-admin, non-health endpoints |
| `GET /admin/up` | Restores normal responses |
| `GET /demo/rate-limit` | Token bucket demo (burst `5`, refill `1` token / `2s`) |
| `POST /api/v1/urls` | Create short URL (`url_create` bucket: burst `30`, `0.5`/s) |
| `GET /:shortCode` | `302` redirect (`url_redirect` bucket: burst `300`, `5`/s) |
| `GET /api/v1/urls/:shortCode/analytics` | Click analytics |
| `DELETE /api/v1/urls/:shortCode` | Delete short URL and evict from L1 cache |

### Laravel (`http://localhost:8000` local / `http://localhost:8080` Docker)

| Method & Path | Description |
|---|---|
| `GET /up` | Framework health check |
| `GET /demo/products` | Proxies Express `/products` through circuit breaker |
| `GET /demo/unstable` | Proxies Express `/unstable` through circuit breaker |
| `GET /demo/slow` | Proxies Express `/slow` through circuit breaker (times out at 3s) |
| `GET /demo/circuit/status` | Current breaker state & failure count in window |
| `GET /demo/circuit/reset` | Manually closes the circuit |
| `GET /demo/rate-limit` | Token bucket demo (`demo` bucket: burst `5`, `0.5`/s) |
| `POST /api/v1/urls` | Create short URL (`url_create` bucket: burst `30`, `0.5`/s) |
| `GET /{shortCode}` | `302` redirect (`url_redirect` bucket: burst `300`, `5`/s) |
| `GET /api/v1/urls/{shortCode}/analytics` | Click analytics (`url_analytics` bucket: burst `60`, `1`/s) |
| `DELETE /api/v1/urls/{shortCode}` | Delete short URL (`url_delete` bucket: burst `30`, `0.5`/s) |

---

## Quick Start

### Express API
```bash
cd express-api
npm install
npm start          # http://localhost:3000
```

### Laravel App (Local SQLite)
```bash
cd laravel-app
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve  # http://localhost:8000
```

> Set `RATE_LIMITER_DRIVER=cache` in `.env` if you are running locally without Redis. Auto-generated short codes (when `custom_alias` is omitted) require Redis.

### Laravel App (Docker with PostgreSQL & Redis)
```bash
cd laravel-app
docker compose up --build -d
docker compose exec app php artisan migrate
# Nginx available at http://localhost:8080
```

---

## Testing

### Laravel PHPUnit Suite
```bash
cd laravel-app
php artisan test
```
Includes:
- `tests/Feature/CircuitBreakerTest.php` (closed/open/half-open transitions, sliding window aging, probe recovery, 4xx exclusion)
- `tests/Feature/UrlShortenerTest.php` (custom alias, Base62 Redis generation, 409 conflicts, reserved aliases, 410 expiration, analytics, delete, route ordering)
- `tests/Feature/TokenBucketRateLimiterTest.php` (burst & refill, custom token cost, isolated keys, Redis Lua mock, fail-open behavior, 429 & headers on `/demo/rate-limit`, reset)

### Try the Token Bucket Demo
```bash
for i in $(seq 1 7); do
  curl -i -s http://localhost:8000/demo/rate-limit | grep -E "HTTP/|X-RateLimit|Retry-After"
  echo "---"
done
```
Requests 1–5 return `200` with `X-RateLimit-Remaining` stepping down from `4` to `0`; requests 6–7 return `429` with `Retry-After`. Wait 2 seconds and 1 token refills automatically.

---

## Key Environment Variables (`laravel-app/.env`)

| Variable | Default | Purpose |
|---|---|---|
| `EXPRESS_API_URL` | `http://localhost:3000` | Base URL for `express-api` |
| `EXPRESS_TIMEOUT` | `3` | Request timeout in seconds |
| `EXPRESS_CB_FAILURE_THRESHOLD` | `5` | Failures inside window to open circuit |
| `EXPRESS_CB_WINDOW_SECONDS` | `60` | Sliding failure window length |
| `EXPRESS_CB_OPEN_SECONDS` | `30` | Cool-down before half-open probe |
| `RATE_LIMITER_DRIVER` | `redis` | `redis` (Lua) or `cache` (lock fallback) |
| `RATE_LIMITER_REDIS_CONNECTION` | `default` | Redis connection name for rate limits |
| `RATE_LIMITER_KEY_PREFIX` | `rate_limit:tb:` | Redis/cache key prefix |
| `RATE_LIMITER_FAIL_OPEN` | `true` | Allow requests if Redis is unreachable |
