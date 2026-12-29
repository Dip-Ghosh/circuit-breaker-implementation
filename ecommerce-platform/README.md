# haat. — e-commerce platform

A production-ready grocery shop built on **Laravel 13** (PHP 8.3+) as a modular monolith, with a **Vue 3** storefront and admin dashboard.

It brings together everything built in `../laravel-app`: the e-commerce modules, the circuit breaker and the token bucket rate limiter. It adds what a real deployment needs: hardened Docker images, a production compose stack, health checks, security headers, static analysis, CI and runbooks.

- [What is inside](#what-is-inside)
- [Requirements](#requirements)
- [Setup](#setup): [A. no Docker](#option-a--no-docker-sqlite) · [B. Docker dev stack](#option-b--docker-dev-stack-postgresql--redis) · [C. full stack](#option-c--full-local-stack-everything-as-in-production)
- [URLs](#urls)
- [Demo accounts and coupons](#demo-accounts-and-coupons)
- [Configuration](#configuration)
- [Useful commands](#useful-commands)
- [Tests and quality checks](#tests-and-quality-checks)
- [Production](#production)
- [Troubleshooting](#troubleshooting)
- [Project layout](#project-layout)

## What is inside

| Module (`app/Modules`) | What it does |
| --- | --- |
| **Auth** | JWT access tokens (15 min) with refresh-token rotation in an HTTP-only cookie. Detects reuse of a stolen refresh token and revokes every session. Redis blocklist, and instant revocation when roles change or an account is banned. |
| **Catalog** | Categories, products, SKU variants with JSONB attributes. Search uses Elasticsearch 8 behind a **circuit breaker**, with a PostgreSQL fallback. Similar products use pgvector. |
| **Cart** | Guest carts (HTTP-only cookie) and signed-in carts, merged at login. Coupons, VAT, free-delivery threshold. |
| **Inventory** | Multi-warehouse stock with optimistic locking. Flash-sale reservations through an atomic Redis Lua script. |
| **Order** | Idempotent checkout (`Idempotency-Key` header), an order state machine and shipments per warehouse. |
| **Payment** | HMAC-signed webhooks for Stripe, bKash and SSLCommerz. Refunds, cash-on-delivery risk scoring and reconciliation of stuck payments. |
| **Analytics** | Star-schema data warehouse (`analytics_dw`) fed by an ETL worker. The executive dashboard reads only from it. |
| **Notification** | Domain events published to RabbitMQ and consumed by dedicated workers. |
| **Observability** | Request IDs, redacted JSON logs, Prometheus metrics, Sentry, and slow-query logging. |
| **Admin** | Catalogue, orders, refunds, users, roles and coupons, protected by Spatie RBAC. |

Shared infrastructure in `app/Services`: `CircuitBreaker` (sliding-window, cache-backed, half-open probing) and `TokenBucketRateLimiter` (atomic Redis Lua script, `X-RateLimit-*` headers, fail-open).

Three PostgreSQL databases keep the modules apart: `core_db`, `catalog_db` (with pgvector) and `analytics_dw`. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Requirements

| Setup | You need |
| --- | --- |
| A. No Docker | PHP 8.3+ with `pdo_sqlite`, Composer 2, Node 22 (or Docker, to build the frontend with `make assets`) |
| B. Docker dev stack | Docker with Compose v2, Composer (or run `composer install` inside the container) |
| C. Full stack | Docker with Compose v2, about 6 GB free RAM (Elasticsearch, RabbitMQ) |

Vite 8 needs **Node 22**. If your local Node is older, use `make assets` and `make test-js`: they run Node 22 in a throwaway container.

## Setup

Clone the repository, then work from this folder:

```bash
cd ecommerce-platform
```

### Option A — no Docker (SQLite)

The quickest way to see the shop. Search falls back to the database and RabbitMQ publishing is off, so no other services are needed.

```bash
composer setup        # see below for what it does
php artisan serve     # http://localhost:8000/store
```

`composer setup` runs these steps, which you can also run one at a time:

```bash
composer install
cp .env.example .env                       # only if .env does not exist
php artisan key:generate
php artisan jwt:secret --force
php artisan ecommerce:migrate --seed       # migrates all 3 SQLite databases + demo data
npm install && npm run build               # or: make assets (Node 22 in Docker)
```

For hot reload while you work on the frontend, run `composer dev` (or `npm run dev` next to `php artisan serve`). The Vite dev server listens on <http://localhost:5173>.

### Option B — Docker dev stack (PostgreSQL + Redis)

Runs the app on PHP's built-in server with PostgreSQL 15 (pgvector) and Redis 7. Elasticsearch and RabbitMQ are left out on purpose.

```bash
cp .env.example .env
composer install                            # vendor/ is mounted into the container
php artisan key:generate && php artisan jwt:secret --force
make assets                                 # build the frontend once
make dev-up                                 # starts the stack, migrates and seeds
```

Open <http://localhost:8000/store>.

The three databases are created by `docker/postgres/init-databases.sql` on the first start. To reset everything: `docker compose -f docker-compose.dev.yml down -v`, then `make dev-up` again.

Optional Vite dev server in Docker: `docker compose -f docker-compose.dev.yml --profile vite up -d node`.

### Option C — full local stack (everything, as in production)

Nginx, PHP-FPM, queue and RabbitMQ workers, scheduler, Elasticsearch and RabbitMQ.

```bash
# Linux only, once per boot: Elasticsearch needs this
sudo sysctl -w vm.max_map_count=262144

cp .env.example .env
php artisan key:generate && php artisan jwt:secret --force   # or set APP_KEY / JWT_SECRET by hand
make up                                                     # build images and start the stack

# The full stack does not migrate on start. Run once:
docker compose exec app php artisan ecommerce:migrate --seed
docker compose exec app php artisan ecommerce:reindex-catalog   # fill the Elasticsearch index
```

Open <http://localhost:8080/store>.

Add the monitoring stack (Prometheus, Grafana, Alertmanager, Kibana, exporters):

```bash
make up-obs
```

Stop with `make down` (keeps data volumes). Tail logs with `make logs`.

## URLs

### Application

| Page | Option A / B | Option C |
| --- | --- | --- |
| Storefront | <http://localhost:8000/store> | <http://localhost:8080/store> |
| Admin dashboard | <http://localhost:8000/admin> | <http://localhost:8080/admin> |
| API base | <http://localhost:8000/api/v1> | <http://localhost:8080/api/v1> |
| Liveness probe | <http://localhost:8000/up> | <http://localhost:8080/up> |
| Readiness probe (DBs, cache, Redis) | <http://localhost:8000/health/ready> | <http://localhost:8080/health/ready> |
| Prometheus metrics | <http://localhost:8000/metrics> | <http://localhost:8080/metrics> |
| Vite dev server (hot reload) | <http://localhost:5173> | <http://localhost:5173> (`dev` profile) |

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
curl http://localhost:8000/api/v1/catalog/categories
curl -X POST http://localhost:8000/api/v1/auth/login \
     -H 'Content-Type: application/json' \
     -d '{"email":"customer@example.com","password":"password"}'
```

### Services (Option C)

| Service | URL / address | Sign-in |
| --- | --- | --- |
| PostgreSQL | `localhost:5432` (`core_db`, `catalog_db`, `analytics_dw`) | `postgres` / `secret` |
| Redis | `localhost:6379` | none |
| Elasticsearch | <http://localhost:9200> | none (security off locally) |
| RabbitMQ (AMQP) | `localhost:5672` | `guest` / `guest` |
| RabbitMQ management | <http://localhost:15672> | `guest` / `guest` |
| RabbitMQ metrics | <http://localhost:15692/metrics> | none |
| Grafana | <http://localhost:3001> | `admin` / `admin123` |
| Prometheus | <http://localhost:9090> | none |
| Alertmanager | <http://localhost:9093> | none |
| Kibana | <http://localhost:5601> | none |

The last four start only with `make up-obs`. Option B exposes PostgreSQL and Redis on the same ports. Every host port can be changed with an environment variable: `APP_PORT`, `DEV_APP_PORT`, `DEV_DB_PORT`, `DEV_REDIS_PORT`, `FORWARD_DB_PORT`, `FORWARD_REDIS_PORT`, `FORWARD_ES_PORT`, `FORWARD_RABBITMQ_PORT`, `FORWARD_RABBITMQ_MGMT_PORT`, `FORWARD_GRAFANA_PORT`, `FORWARD_PROMETHEUS_PORT`, `FORWARD_ALERTMANAGER_PORT`, `FORWARD_KIBANA_PORT`.

These credentials are local defaults only. Production values come from `.env.production`.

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

All settings live in `.env` (template: `.env.example`, production template: `.env.production.example`). The ones you are most likely to change:

| Variable | Default | What it does |
| --- | --- | --- |
| `APP_URL` | `http://localhost:8000` | Public base URL |
| `DB_CONNECTION` | `sqlite` | `pgsql` for PostgreSQL (set by the Docker stacks) |
| `DB_CATALOG_DATABASE`, `DB_ANALYTICS_DATABASE` | `catalog_db`, `analytics_dw` | The other two databases |
| `JWT_SECRET`, `JWT_TTL` | empty, `15` | Set with `php artisan jwt:secret`; access token lifetime in minutes |
| `RATE_LIMITER_DRIVER` | `cache` | Use `redis` wherever Redis is available |
| `ELASTICSEARCH_HOST` | `http://127.0.0.1:9200` | If unreachable, search falls back to the database |
| `RABBITMQ_ENABLED` | `false` | Publish domain events to RabbitMQ |
| `STRIPE_/BKASH_/SSLCOMMERZ_WEBHOOK_SECRET` | empty | Local placeholders are used when empty. In production a missing secret switches that webhook off |
| `ECOM_CURRENCY`, `ECOM_TAX_RATE`, `ECOM_SHIPPING_FLAT`, `ECOM_FREE_SHIPPING_THRESHOLD` | `BDT`, `0.05`, `80`, `2000` | Shop pricing |
| `METRICS_BEARER_TOKEN` | empty | Extra protection for `/metrics` |
| `SENTRY_LARAVEL_DSN`, `VITE_SENTRY_DSN` | empty | Error tracking for backend and frontend |

Shop settings: `config/ecommerce.php`. Rate limit presets per route group: `config/rate_limiter.php`.

## Useful commands

Run `make help` for every Make target.

| Command | What it does |
| --- | --- |
| `php artisan ecommerce:migrate [--fresh] [--seed]` | Migrate all three databases (`--fresh` wipes them first) |
| `php artisan ecommerce:reindex-catalog` | Rebuild the Elasticsearch product index |
| `php artisan ecommerce:create-admin you@example.org --role="Super Admin"` | Create or promote a staff account (use this in production) |
| `php artisan ecommerce:reconcile-payments` | Resolve stuck payments (scheduled every 15 min) |
| `php artisan ecommerce:prune-expired-tokens` | Delete expired refresh tokens (scheduled hourly) |
| `php artisan ecommerce:mark-abandoned-carts` | Mark abandoned carts (scheduled hourly) |
| `make dev-shell` | Shell in the dev app container |
| `make logs` | Tail app and worker logs (full stack) |

In Docker, prefix artisan commands with `docker compose exec app` (full stack) or `docker compose -f docker-compose.dev.yml exec app` (dev stack).

## Tests and quality checks

```bash
make ci               # Pint + Larastan + PHPUnit + Vitest
php artisan test      # backend: in-memory SQLite for all 3 databases, no services needed
composer lint         # code style check (composer lint:fix to fix)
composer analyse      # Larastan level 5
make test-js          # frontend unit tests (Vitest, Node 22 in Docker)
npm run test:e2e      # Playwright, against a running shop (E2E_BASE_URL=http://127.0.0.1:8000)
```

CI (`.github/workflows/ecommerce-platform.yml` at the repo root) runs Pint, Larastan, `composer audit`, `npm audit`, PHPUnit on PHP 8.3 and 8.4, Vitest and the production build. It then builds both Docker images and pushes them to GHCR on `main`.

Larastan runs at level 5. Errors inherited from the original code are recorded in `phpstan-baseline.neon`, so CI fails on any **new** error. Shrink the baseline over time.

## Production

Two immutable images come from one `Dockerfile`:

- `--target app`: PHP-FPM, also used for the queue, scheduler and RabbitMQ consumers
- `--target web`: Nginx, with the compiled storefront baked in

```bash
make images                                   # build both images locally
cp .env.production.example .env.production    # fill in every secret
APP_IMAGE=... WEB_IMAGE=... make prod-up      # start the stack
make prod-ps                                  # check status
docker compose -f docker-compose.prod.yml --env-file .env.production \
  exec app php artisan ecommerce:create-admin you@example.org
```

`docker-compose.prod.yml` runs the whole stack. A one-shot `migrate` job runs before anything else starts. Security-sensitive defaults fail closed: a gateway with no webhook secret has its webhook switched off, and demo accounts are never seeded.

Read **[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)** before the first deploy. It covers secrets, TLS and load balancers, the first Super Admin, search indexing, scaling, backups, rollback and incident checks.

## Troubleshooting

| Problem | Fix |
| --- | --- |
| Blank page or `Vite manifest not found` | Build the frontend: `npm run build` or `make assets` |
| `npm run build` fails with a syntax or engine error | Your Node is older than 22. Use `make assets` |
| Elasticsearch exits straight away (Linux) | `sudo sysctl -w vm.max_map_count=262144` |
| Search returns nothing on the full stack | `docker compose exec app php artisan ecommerce:reindex-catalog` |
| `relation does not exist` on the full stack | Migrations have not run: `docker compose exec app php artisan ecommerce:migrate --seed` |
| Port already in use | Change the port, for example `APP_PORT=8081 make up` or `DEV_APP_PORT=8001 make dev-up` |
| `.env` changes ignored | `php artisan config:clear` |

## Project layout

```text
app/Modules/          Business modules (Auth, Catalog, Cart, Inventory, Order, Payment, ...)
app/Services/         Circuit breaker, token bucket rate limiter
app/Http/             Security headers + token bucket middleware, health controller
config/ecommerce.php  Shop settings (pricing, payments, auth, search)
config/rate_limiter.php  Rate limit presets per route group
database/migrations/  core_db; catalog/ and analytics/ hold the other two databases
resources/js/ecommerce/  Vue 3 storefront + admin (Pinia, Vue Router, Tailwind 4)
docker/               Nginx template, PHP/FPM config, entrypoint, Postgres init, observability
e2e/                  Playwright end-to-end tests
docs/                 Architecture, API, deployment runbook
```
