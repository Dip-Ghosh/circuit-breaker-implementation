# Laravel app (Circuit Breaker Demo + URL Shortener)

Single Laravel application combining:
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
