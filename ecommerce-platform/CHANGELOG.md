# Changelog

## Unreleased

### Changed
- **Product catalogue moved from PostgreSQL to MongoDB 8** (`catalog_db`). One document per product with its SKU variants embedded; categories and embeddings in their own collections. Integer ids from an atomic counter, so `core_db` references (cart items, stock, order lines) are unchanged.
- **Vector search moved from pgvector to Elasticsearch** `dense_vector` (HNSW, cosine). Without Elasticsearch, similar products fall back to a bounded cosine scan in MongoDB.
- Search fallback (circuit breaker open) now runs on MongoDB aggregations; responses report `engine: mongodb` instead of `catalog_db`/`pgvector`.
- **Code restructured from `app/Modules` into layers**: every model in `app/Models` (`User` stays `App\Models\User`), plus `app/Domain` (enums, rules, exceptions), `app/Application`, `app/Infrastructure` and `app/Http`. `CartIdentity` is a plain value object; cookie handling moved to `App\Http\Support\GuestCartCookie`.
- PostgreSQL image is `postgres:15` and holds `core_db` and `analytics_dw` only. Analytics stays on PostgreSQL (see docs/ARCHITECTURE.md).

### Added
- `mongodb` service (auth on, small WiredTiger cache), MongoDB exporter, `MongoDbDown` alert, MongoDB in `/health/ready`; the entrypoint refuses a default `MONGODB_PASSWORD` in production.
- Admin catalogue: replace a product's variants in one PATCH (ids kept per SKU); duplicate SKUs return 422.
- `tests/Unit/ArchitectureTest.php` enforces the layer dependency rule; tests for the admin catalogue and Elasticsearch kNN.

### Fixed
- Tests no longer reach a running Redis (flash-sale keys leaked between runs when the dev stack was up).
- 59 stale entries removed from `phpstan-baseline.neon`.

### Upgrade notes
- Run `ecommerce:migrate --seed` (or re-import your catalogue into MongoDB), then `ecommerce:reindex-catalog`. The old `catalog_db` in PostgreSQL is no longer read; drop it once you have checked the new catalogue.
- Drain queued jobs before deploying: their payloads contain the old `App\Modules\...` class names.

## Unreleased

### Changed
- One `docker-compose.yml` for every environment. `docker-compose.dev.yml` and `docker-compose.prod.yml` are gone: live-code development is the `dev` profile, and production is the same file with a production `.env` (`APP_IMAGE`, `WEB_IMAGE`, `APP_PORT`, passwords)
- The full local stack runs the built images instead of bind-mounting the source. The bind mount had replaced the image's `vendor/`, `bootstrap/cache` and `storage/`, so workers crashed (`PailServiceProvider` not found) and pages failed (unwritable view cache)
- A one-shot `migrate` job migrates and seeds before the app and workers start, locally and in production. In production the seeder creates roles only
- PostgreSQL, Redis, Elasticsearch, RabbitMQ and the monitoring tools are published on `127.0.0.1` only
- Everything runs in Docker: `make env` creates `.env` with generated keys, and `make test`, `lint`, `analyse`, `artisan` and `composer` run in containers. Dev containers run as the host user
- Module HTTP code moved to `app/Modules/<Module>/Http/{Controllers,Middleware}` (namespace `App\Modules\<Module>\Http\...`)

### Security
- In production the containers refuse to start with a missing or default database, Redis or RabbitMQ password

### Fixed
- Larastan: removed two stale baseline entries that made `composer analyse` fail

## 1.0.0 — 2026-12-29

First release as a standalone project, created from the e-commerce work in `../laravel-app`.

### Carried over
- All e-commerce modules: Auth (JWT + refresh rotation + blocklist), Catalog (Elasticsearch + PostgreSQL fallback + pgvector), Cart, Inventory (flash-sale Lua reservations), Order (idempotent checkout, state machine), Payment (HMAC webhooks, refunds, COD risk), Analytics (star schema + ETL), Notification (RabbitMQ), Observability, Admin
- Circuit breaker and token bucket rate limiter as shared infrastructure
- Vue 3 storefront and admin, PHPUnit, Vitest and Playwright suites, Docker and observability stack

### Left out
- URL shortener, `/demo/*` routes and the Express client (not part of the shop)

### Changed
- Laravel 13.49 skeleton; standard Vite 8 + Vitest 5 instead of `vite-plus`
- API versioned under `/api/v1`; token bucket limits on every route group (auth, search, cart, checkout, flash sales, webhooks)

### Fixed (bugs carried over from the original)
- Controllers caught every `RuntimeException`, including database errors: SQL could leak to clients and the request crashed on string error codes. Business errors now use `ShopException`
- `/metrics` token and RabbitMQ management port were read with `env()` at runtime, which breaks under `config:cache`
- Payment webhook secrets defaulted to public placeholders in every environment; now only in local/testing (fail closed)
- Flash-price sorting depended on the SQLite version (string vs number comparison)
- Nested rate limit buckets overwrote each other's headers
- Nginx overwrote `X-Forwarded-Proto` and trusted `X-Forwarded-For` from any private address (spoofable)
- Product page was missing the `buy-box` test id used by the end-to-end suite

### Added
- Multi-target production Dockerfile (`app`, `web`), `docker-compose.prod.yml` with a migrate job, health checks, resource limits and password-protected Redis
- `/health/ready` readiness probe, security headers + CSP/HSTS, trusted proxies, JSON logs on stderr
- `ecommerce:create-admin` and `ecommerce:reindex-catalog` commands; demo accounts never seeded in production
- Production password policy, `DB::prohibitDestructiveCommands()`, strict Eloquent mode outside production
- Larastan (level 5 + baseline), CI workflow with image publishing to GHCR, Dependabot, Makefile, runbooks
