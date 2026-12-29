# Express API (Circuit Breaker Demo + URL Shortener)

Single Express.js application combining:
- Circuit breaker demo endpoints called by the Laravel app (`../laravel-app`)
- Production-patterned URL Shortener (Base62 token-range ID allocator, L1 LRU cache with negative caching, single-flight coalescing, lazy `410 Gone` expiration, and async fire-and-forget click analytics)
- Token Bucket rate limiter (`src/rateLimiter.js`) with an in-memory store for local dev and a Redis Lua store (`RedisTokenBucketStore`) for multi-node deployments

## Run Locally

```bash
npm install
npm start          # http://localhost:3000
```

## Run with Docker

```bash
docker build -t express-api .
docker run -p 3000:3000 express-api
```

## Endpoints

### Health & Circuit Breaker Demo

| Endpoint | Behaviour |
|---|---|
| `GET /health` | Always OK; returns `forceDown`, timestamp, cache & URL counts |
| `GET /products` | Normal JSON response |
| `GET /unstable` | Fails with HTTP 500 about 70% of the time |
| `GET /slow` | Responds after 5s (Laravel times out at 3s) |
| `GET /admin/down` | Makes every endpoint (except `/health` and `/admin/*`) return 503 |
| `GET /admin/up` | Brings the API back |
| `GET /demo/rate-limit` | Token bucket demo (burst `5`, refills `1` token every `2s`) |

### URL Shortener

| Endpoint | Behaviour |
|---|---|
| `POST /api/v1/urls` | Create a short URL (`long_url`, optional `custom_alias` and `expires_at`) |
| `GET /:shortCode` | HTTP `302` redirect with lazy `410 Gone` expiration and async click tracking |
| `GET /api/v1/urls/:shortCode/analytics` | Click counts, referrers, and recent events |
| `DELETE /api/v1/urls/:shortCode` | Delete a short URL and evict it from the L1 cache |

Reserved aliases: `api`, `health`, `admin`, `docs`, `demo`, `products`, `unstable`, `slow`.

## Quick URL Shortener Test

```bash
curl -X POST http://localhost:3000/api/v1/urls \
  -H "Content-Type: application/json" \
  -d '{"long_url":"https://example.com/articles/system-design","custom_alias":"sd-guide"}'

curl -i http://localhost:3000/sd-guide
curl http://localhost:3000/api/v1/urls/sd-guide/analytics
```

## Test

```bash
npm test           # node:test tests, no server needed
npm run lint       # syntax check
```
