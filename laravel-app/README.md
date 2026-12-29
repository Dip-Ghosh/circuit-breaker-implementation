# Laravel app (E-commerce Storefront, Circuit Breaker Demo, URL Shortener)

Single Laravel application combining:
- An e-commerce API with a Vue storefront (see [Storefront](#storefront-e-commerce-shop))
- A cache-backed circuit breaker calling the Express API (`../express-api`)
- A URL Shortener module (Base62 Redis token-range allocator, stampede lock + negative cache, async click analytics queue, hourly expiration pruning, and Docker Compose setup)
- A distributed Token Bucket rate limiter (atomic Redis Lua script using Redis `TIME`, cache-lock fallback, standard `X-RateLimit-*` & `Retry-After` headers)

## Where the code is

### Circuit Breaker Demo
| File | Purpose |
|---|---|
| `app/Services/CircuitBreaker/CircuitBreaker.php` | The breaker (closed, open, half-open) |
| `app/Services/CircuitBreaker/CircuitOpenException.php` | Thrown when open and no fallback is given |
| `app/Services/ExpressClient.php` | HTTP client for Express, wrapped by the breaker |
| `app/Http/Controllers/DemoController.php` | Demo endpoints (`/demo/*`) |
| `config/services.php` (`express` key) | URL, timeouts and breaker settings |
| `tests/Feature/CircuitBreakerTest.php` | Tests for the breaker |

### URL Shortener
| File | Purpose |
|---|---|
| `database/migrations/*_create_short_urls_table.php` | `short_urls` table |
| `database/migrations/*_create_url_click_events_table.php` | Separate `url_click_events` table |
| `app/Models/ShortUrl.php`, `app/Models/UrlClickEvent.php` | Eloquent models |
| `app/Services/Base62TokenRangeService.php` | Redis `INCRBY` block allocator + Base62 scrambling |
| `app/Http/Requests/StoreShortUrlRequest.php` | `http`/`https` validation, custom alias & TTL rules |
| `app/Jobs/RecordUrlClickJob.php` | Async click analytics off the redirect path |
| `app/Http/Controllers/UrlShortenerController.php` | `store`, `redirect` (302 + stampede lock + negative cache), `analytics`, `destroy` |
| `app/Console/Commands/PruneExpiredUrls.php` | Chunked hourly cleanup command (`urls:prune-expired`) |
| `routes/api.php`, `routes/web.php`, `routes/console.php` | Rate-limited routes & schedule |
| `Dockerfile`, `docker-compose.yml`, `docker/nginx/default.conf` | Docker stack (PHP-FPM, Nginx, Queue, Scheduler, PostgreSQL, Redis) |
| `tests/Feature/UrlShortenerTest.php` | Tests for the URL shortener |

### Token Bucket Rate Limiter
| File | Purpose |
|---|---|
| `config/rate_limiter.php` | Driver (`redis` / `cache`), key prefix, `fail_open`, and named bucket presets |
| `app/Services/RateLimiter/TokenBucketRateLimiter.php` | Atomic Redis Lua script + `Cache::lock()` fallback |
| `app/Services/RateLimiter/TokenBucketResult.php` | Result DTO generating `X-RateLimit-*` and `Retry-After` headers |
| `app/Http/Middleware/TokenBucketMiddleware.php` | Reusable `token_bucket` middleware alias |
| `tests/Feature/TokenBucketRateLimiterTest.php` | Burst, refill, cost, Redis Lua mock, fail-open & HTTP 429 tests |

Test the live endpoint: `GET http://localhost:8000/demo/rate-limit` (burst `5`, refills `1` token every `2s`).

## Storefront (e-commerce shop)

A grocery-style shop called **haat.** built on the e-commerce API. It runs at `/store`, and the admin dashboard runs at `/admin`.

- **API:** `routes/ecommerce.php`, with modules in `app/Modules/*`. Catalogue browsing, search with a database fallback when Elasticsearch is down, guest and signed-in carts, idempotent checkout, and payment webhooks.
- **Front end:** Vue 3, Pinia and Tailwind 4, in `resources/js/ecommerce`. It has a category sidebar (a drawer on phones), product cards whose **Add to cart** button turns into a − qty + stepper, a cart drawer with free-delivery progress, coupons, checkout and orders.
- **Demo data:** `database/seeders/EcommerceSeeder.php`. It creates 10 departments, about 110 products with flash deals and one sold-out item, 4 warehouses, 8 accounts and 4 coupons. You can run it more than once.

### Run the shop locally (Docker)

You need only Docker. The stack runs PHP 8.4, PostgreSQL with pgvector, and Redis.

```bash
cp .env.example .env
docker compose -f docker-compose.dev.yml build app
docker compose -f docker-compose.dev.yml up -d postgres redis
docker compose -f docker-compose.dev.yml run --rm app composer install
docker compose -f docker-compose.dev.yml run --rm app sh -c "php artisan key:generate && php artisan jwt:secret --force"
docker compose -f docker-compose.dev.yml run --rm app php artisan ecommerce:migrate --fresh --seed
docker run --rm -v "$PWD":/app -w /app node:22-alpine sh -c "npm ci && npm run build"
docker compose -f docker-compose.dev.yml up -d app     # http://localhost:8000/store
```

On Linux, add `-u "$(id -u):$(id -g)"` after `run --rm` so that files are created with your user as owner. For hot reload, run `docker compose -f docker-compose.dev.yml --profile vite up -d node` instead of the build step.

| Account | Email | Password |
| --- | --- | --- |
| Customer | `customer@example.com` | `password` |
| Super Admin | `admin@example.com` | `password` |
| Catalogue, orders, analytics and support staff | `catalog@`, `orders@`, `analyst@`, `support@example.com` | `password` |

Coupons:
- `WELCOME10`: 10% off a first order of ৳500 or more
- `SAVE100`: ৳100 off orders of ৳1,000 or more
- `BIGBASKET15`: 15% off orders of ৳3,000 or more
- `EID2025`: expired, to show the error message

### Storefront tests

```bash
# API: PHPUnit, using in-memory SQLite
docker compose -f docker-compose.dev.yml run --rm app php artisan test
# Front-end units: Vitest, for the cart store, QuantityStepper and ProductCard
docker run --rm -v "$PWD":/app -w /app node:22-alpine npm test
# End to end: Playwright, against the running shop
docker run --rm --network host -v "$PWD":/app -w /app mcr.microsoft.com/playwright:v1.66.1-noble npx playwright test
```

The Playwright tests browse, use the sidebar, search, sort and filter, add to cart, change quantities, use the cart drawer, apply a coupon, sign in at checkout and place an order, and open the mobile category drawer. Screenshots are saved to `e2e/screenshots/` and the HTML report to `e2e/.report/`. CI runs all three suites; see `.github/workflows/ci.yml`.

## Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate        # creates cache, jobs, short_urls, url_click_events tables
php artisan serve          # http://localhost:8000
```

In production use `CACHE_STORE=redis` and `QUEUE_CONNECTION=redis` so all servers and workers share circuit breaker state, URL cache, locks, and queues. Auto-generated short codes (when `custom_alias` is omitted) also require Redis (`bcmath` and `redis` PHP extensions).

## Docker Setup

```bash
docker compose up --build -d
docker compose exec app php artisan migrate
```

Nginx serves the app on `http://localhost:8080` with PostgreSQL, Redis, a queue worker, and the scheduler.

## Circuit Breaker Demo

1. Start Express: `cd ../express-api && npm install && npm start`
2. Start Laravel as above.
3. Open these URLs:

```
http://localhost:8000/demo/products         # works
http://localhost:8000/demo/circuit/status   # {"state":"closed", ...}
http://localhost:8000/demo/unstable         # refresh several times: failures pile up
http://localhost:8000/demo/circuit/status   # {"state":"open", ...}
http://localhost:8000/demo/products         # 503 fallback, instantly, Express not called
```

You can also stop Express, or call `http://localhost:3000/admin/down`, then refresh
`/demo/products` five times to trip the breaker. After 30 seconds the circuit is
half-open and one request is allowed through. If it succeeds, the circuit closes.
Use `/demo/circuit/reset` to close it manually.

## URL Shortener API

```bash
curl -X POST http://localhost:8000/api/v1/urls \
  -H "Content-Type: application/json" \
  -d '{"long_url":"https://example.com/articles/system-design","custom_alias":"sd-guide"}'

curl -i http://localhost:8000/sd-guide
curl http://localhost:8000/api/v1/urls/sd-guide/analytics
curl -X DELETE http://localhost:8000/api/v1/urls/sd-guide
```

Reserved aliases: `api`, `health`, `admin`, `docs`, `demo`, `up`.

## Settings (`.env`)

```
EXPRESS_API_URL=http://localhost:3000
EXPRESS_TIMEOUT=3
EXPRESS_CONNECT_TIMEOUT=2
EXPRESS_CB_FAILURE_THRESHOLD=5   # failures within the window that open the circuit
EXPRESS_CB_WINDOW_SECONDS=60
EXPRESS_CB_OPEN_SECONDS=30       # how long to fail fast before the trial request
```

## Tests

```bash
php artisan test
```
