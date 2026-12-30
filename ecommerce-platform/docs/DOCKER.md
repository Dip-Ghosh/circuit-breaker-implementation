# Docker Running Guide & URL Directory

Everything in `ecommerce-platform` (**haat.**) runs in Docker through a single [docker-compose.yml](../docker-compose.yml). You do not need PHP, Composer, or Node installed on your machine.

Commands below are shown both **without `make`** (using `docker compose` directly) and **with `make`** (shortcuts defined in [Makefile](../Makefile)). On this machine, `make` is not installed, so use the `docker compose` commands.

---

## 1. Prerequisites

- Docker with Compose v2 (verify with `docker --version && docker compose version`)
- ~6 GB free RAM for the full stack (more when observability is enabled)
- **Linux only:** Elasticsearch requires `vm.max_map_count >= 262144`:
  ```bash
  sysctl -n vm.max_map_count
  # If below 262144:
  sudo sysctl -w vm.max_map_count=262144
  ```
  (To persist across reboots, add `vm.max_map_count=262144` to `/etc/sysctl.conf`.)

---

## 2. Quick Start (One Command)

Run the full stack (Nginx, PHP-FPM, workers, scheduler, PostgreSQL, MongoDB, Redis, Elasticsearch, RabbitMQ, migrations, demo seed data, and search indexing):

```bash
cd /home/dip-ghosh/code/circuit-breaker-implementation/ecommerce-platform && sh docker/init-env.sh && docker compose up -d --build --wait && docker compose exec app php artisan ecommerce:reindex-catalog
```

With `make`:

```bash
make up
```

To also start the monitoring and log UIs (Prometheus, Grafana, Alertmanager, Kibana, Fluent Bit, and exporters):

```bash
docker compose --profile observability up -d --wait
```

With `make`:

```bash
make up-obs
```

---

## 3. Step-by-Step Instructions

### Option A: Full stack (production-like images on `:8080`)

1. **Enter the project folder**
   ```bash
   cd /home/dip-ghosh/code/circuit-breaker-implementation/ecommerce-platform
   ```
2. **Prepare `.env`** (creates it from `.env.example` if missing and generates empty `APP_KEY` / `JWT_SECRET`; safe to re-run):
   ```bash
   sh docker/init-env.sh          # or: make env
   ```
3. **Build images, start all services, migrate, and seed demo data**
   ```bash
   docker compose up -d --build --wait
   ```
   Startup order:
   1. `postgres`, `mongodb`, and `redis` become healthy.
   2. The one-shot `migrate` job migrates all three databases (`core_db`, `catalog_db`, `analytics_dw`) and seeds demo data (outside production).
   3. `elasticsearch`, `rabbitmq`, `app` (PHP-FPM), `queue`, `scheduler`, `es-worker`, `etl-worker`, and `notification-worker` start.
   4. `nginx` starts once `app` is healthy.
4. **Index the product catalogue into Elasticsearch**
   ```bash
   docker compose exec app php artisan ecommerce:reindex-catalog
   ```
5. **Verify health**
   ```bash
   docker compose ps
   curl http://localhost:8080/health/ready
   ```

> **Note:** The full stack bakes source code and built assets into the Docker images. After changing code, rebuild with `docker compose up -d --build --wait` (or `make up`), or use Option B for live editing.

### Option B: Dev profile (live PHP edits on `:8000` + Vite HMR on `:5173`)

1. **Prepare `.env`**
   ```bash
   sh docker/init-env.sh
   ```
2. **Build the dev PHP image**
   ```bash
   docker compose build dev
   ```
3. **Install PHP dependencies (first time, if `vendor/autoload.php` is missing)**
   ```bash
   docker compose run --rm --no-deps dev composer install --no-interaction
   ```
4. **Build frontend assets (first time, if `public/build/manifest.json` is missing)**
   ```bash
   docker run --rm -u "$(id -u):$(id -g)" -e npm_config_cache=/tmp/.npm -v "$PWD":/app -w /app node:22-alpine sh -c "npm ci --no-audit --no-fund && npm run build"
   ```
5. **Start the dev server (plus PostgreSQL, MongoDB, Redis), migrate, and seed**
   ```bash
   docker compose up -d --wait dev
   docker compose exec dev php artisan ecommerce:migrate --seed
   ```
6. **(Optional) Start Vite hot reload**
   ```bash
   docker compose up -d vite
   ```
   When stopping Vite (`docker compose stop vite`), remove `public/hot` if left behind so `:8000` serves `public/build` again.

With `make`: `make dev` and `make vite`.

---

## 4. All URLs & Ports

All backing services and observability UIs bind to `127.0.0.1` (`FORWARD_BIND`) by default, so they are reachable from this machine only.

### Application & Health URLs

| What | Full stack (`:8080`) | Dev profile (`:8000`) | Notes |
| --- | --- | --- | --- |
| Root redirect | http://localhost:8080/ | http://localhost:8000/ | Redirects to `/store` |
| Storefront home | http://localhost:8080/store | http://localhost:8000/store | Vue 3 storefront |
| Admin dashboard | http://localhost:8080/admin | http://localhost:8000/admin | Staff roles only |
| API base (v1) | http://localhost:8080/api/v1 | http://localhost:8000/api/v1 | JSON REST API |
| Liveness probe | http://localhost:8080/up | http://localhost:8000/up | Process alive check |
| Readiness probe | http://localhost:8080/health/ready | http://localhost:8000/health/ready | Checks PostgreSQL (`core_db`, `analytics_dw`), MongoDB (`catalog_db`), cache, Redis |
| Prometheus metrics | http://localhost:8080/metrics | http://localhost:8000/metrics | Private networks only (+ bearer token if `METRICS_BEARER_TOKEN` is set) |
| Nginx health | http://localhost:8080/nginx-health | — | Returns `ok` without touching PHP |
| Nginx status | http://localhost:8080/nginx_status | — | `stub_status`; private networks only |
| Vite dev server (HMR) | — | http://localhost:5173 | Only when `vite` service is running |

### Storefront & Admin Pages

Replace `8080` with `8000` when using the dev profile.

| URL | Page | Access |
| --- | --- | --- |
| http://localhost:8080/store | Home (featured products, deals, departments) | Public |
| http://localhost:8080/store/c/{slug} | Category listing | Public |
| http://localhost:8080/store/search?q=rice | Search results | Public |
| http://localhost:8080/store/deals | Flash deals | Public |
| http://localhost:8080/store/p/{slug} | Product detail | Public |
| http://localhost:8080/store/cart | Shopping cart | Public (guest cookie or signed in) |
| http://localhost:8080/store/login | Sign in | Guest only |
| http://localhost:8080/store/register | Create account | Guest only |
| http://localhost:8080/store/checkout | Checkout | Sign-in required |
| http://localhost:8080/store/orders | Order history | Sign-in required |
| http://localhost:8080/store/orders/{orderNumber} | Order detail | Sign-in required |
| http://localhost:8080/store/pay/{reference} | Sandbox online payment page | Sign-in required |
| http://localhost:8080/admin | Analytics dashboard (reads `analytics_dw`) | Staff roles only |

### Backing Services (Full stack; default local credentials)

| Service | URL / Connection | Sign-in | Env override |
| --- | --- | --- | --- |
| RabbitMQ Management UI | http://127.0.0.1:15672 | `guest` / `guest` | `FORWARD_RABBITMQ_MGMT_PORT` |
| RabbitMQ AMQP | `127.0.0.1:5672` | `guest` / `guest` | `FORWARD_RABBITMQ_PORT` |
| RabbitMQ Metrics | http://127.0.0.1:15692/metrics | None | `FORWARD_RABBITMQ_PROM_PORT` |
| Elasticsearch API | http://127.0.0.1:9200 | None locally | `FORWARD_ES_PORT` |
| Elasticsearch cluster health | http://127.0.0.1:9200/_cluster/health | None locally | `FORWARD_ES_PORT` |
| Elasticsearch indices | http://127.0.0.1:9200/_cat/indices?v | None locally | `FORWARD_ES_PORT` |
| PostgreSQL 15 (`core_db`, `analytics_dw`) | `127.0.0.1:5432` | `postgres` / `secret` | `FORWARD_DB_PORT` |
| MongoDB 8 (`catalog_db`, auth source `admin`) | `mongodb://127.0.0.1:27017` | `catalog` / `secret` | `FORWARD_MONGODB_PORT` |
| Redis 7 | `127.0.0.1:6379` | None locally | `FORWARD_REDIS_PORT` |

### Observability UIs (`--profile observability`)

Start with `docker compose --profile observability up -d --wait` (or `make up-obs`).

| Service | URL | Sign-in | Notes |
| --- | --- | --- | --- |
| Grafana | http://127.0.0.1:3001 | `admin` / `admin123` | Pre-provisioned e-commerce overview dashboard (`GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD`) |
| Prometheus | http://127.0.0.1:9090 | None | Targets, PromQL queries, alert rules |
| Alertmanager | http://127.0.0.1:9093 | None | Active and silenced alerts |
| Kibana | http://127.0.0.1:5601 | None | Structured JSON logs shipped from `app_logs` by Fluent Bit |

Internal-only services started with `--profile observability` (no host port; scraped inside Docker by Prometheus): `postgres-exporter`, `mongodb-exporter`, `redis-exporter`, `nginx-exporter`, `php-fpm-exporter`, and `fluent-bit`.

---

## 5. API Endpoints (`/api/v1`)

Base URL: `http://localhost:8080/api/v1` (or `:8000/api/v1` on dev). Full payload reference: [API.md](API.md).

| Area | Endpoints |
| --- | --- |
| Auth | `POST /auth/register`, `POST /auth/login`, `POST /auth/refresh`, `POST /auth/logout`, `POST /auth/logout-all`, `GET /auth/me` |
| Catalogue | `GET /catalog/home`, `GET /catalog/categories`, `GET /catalog/products`, `GET /catalog/products/{slug}`, `GET /catalog/products/{slug}/related`, `GET /catalog/products/{slug}/similar`, `POST /catalog/semantic-search` |
| Inventory | `GET /inventory/variants/{variantId}`, `POST /flash-sales/variants/{variantId}/reserve` |
| Cart | `GET /cart`, `POST /cart/items`, `PATCH /cart/items/{variantId}`, `DELETE /cart/items/{variantId}`, `POST /cart/coupon` |
| Checkout & Orders | `POST /checkout` (`Idempotency-Key` header required), `GET /orders`, `GET /orders/{orderNumber}` |
| Payments (sandbox) | `POST /orders/{orderNumber}/payment`, `GET /payments/sandbox/{reference}`, `POST /payments/sandbox/{reference}` |
| Webhooks | `POST /payments/webhooks/{stripe\|bkash\|sslcommerz}` |
| Admin (RBAC) | `GET/POST /admin/catalog/products`, `PATCH /admin/catalog/products/{productId}`, `POST /admin/catalog/products/{productId}/embedding`, `POST /admin/catalog/reindex`, `GET /admin/orders`, `POST /admin/orders/{orderId}/transition`, `POST /admin/orders/{orderId}/refund`, `GET /admin/analytics/dashboard`, `GET /admin/users`, `POST /admin/users/{userId}/roles`, `POST /admin/users/{userId}/ban`, `GET/POST /admin/coupons` |

Quick smoke checks:

```bash
curl http://localhost:8080/api/v1/catalog/categories
curl -X POST http://localhost:8080/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"customer@example.com","password":"password"}'
```

---

## 6. Demo Accounts & Coupons (Local Only)

Demo accounts are seeded only outside production. All use the password **`password`**.

| Role | Email | Typical area |
| --- | --- | --- |
| Super Admin | `admin@example.com` | Everything (storefront + all admin APIs) |
| Catalog Manager | `catalog@example.com` | Admin catalogue |
| Order/Warehouse Manager | `orders@example.com` | Admin orders & refunds |
| Finance/Analytics Viewer | `analyst@example.com` | Admin analytics dashboard |
| Support Agent | `support@example.com` | Admin orders |
| Customer | `customer@example.com` | Storefront, checkout, orders *(also `mitu@example.com`, `imran@example.com`)* |

Seeded coupons:

- `WELCOME10` — 10% off first order (min 500 BDT, max 300 BDT)
- `SAVE100` — 100 BDT off orders of 1,000 BDT or more
- `BIGBASKET15` — 15% off orders of 3,000 BDT or more (max 750 BDT)
- `EID2025` — expired coupon (for testing the expired-coupon error)

---

## 7. Day-to-Day Docker Commands

| Task | `docker compose` command | `make` shortcut |
| --- | --- | --- |
| Status of all containers | `docker compose --profile dev --profile observability ps` | `make ps` |
| Tail app & worker logs | `docker compose logs -f migrate app queue es-worker etl-worker notification-worker scheduler` | `make logs` |
| Shell in `app` container | `docker compose exec app sh` | `make shell` |
| Shell in `dev` container | `docker compose exec dev sh` | `make dev-shell` |
| Re-index Elasticsearch | `docker compose exec app php artisan ecommerce:reindex-catalog` | — |
| Re-run migrations + seed | `docker compose exec app php artisan ecommerce:migrate --seed` | — |
| Stop everything (keep data) | `docker compose --profile dev --profile observability down` | `make down` |
| Reset everything (delete volumes) | `docker compose --profile dev --profile observability down -v` | `make reset` |
| Run backend tests | `docker compose up -d --wait mongodb && docker compose run --rm --no-deps dev php artisan test` | `make test` |
| Lint (Pint check) | `docker compose run --rm --no-deps dev composer lint` | `make lint` |
| Static analysis (Larastan) | `docker compose run --rm --no-deps dev composer analyse` | `make analyse` |
| Frontend tests (Vitest) | `docker run --rm -u "$(id -u):$(id -g)" -e npm_config_cache=/tmp/.npm -v "$PWD":/app -w /app node:22-alpine npm test` | `make test-js` |

For production deployment, TLS, secrets, scaling, and backups, see [DEPLOYMENT.md](DEPLOYMENT.md).

---

## 8. Common Troubleshooting

| Symptom | Fix |
| --- | --- |
| Port already in use | Override in `.env`, e.g. `APP_PORT=8081`, `DEV_PORT=8001`, `FORWARD_DB_PORT=5433`, then re-run `docker compose up -d --wait` |
| Elasticsearch exits immediately (Linux) | `sudo sysctl -w vm.max_map_count=262144`, then start again |
| Container unhealthy / `migrate` failed | Check `docker compose ps` and `docker compose logs <service>` |
| Code changes not visible on `:8080` | Rebuild with `docker compose up -d --build --wait`, or develop on `:8000` (Option B) |
| Search returns empty results | Run `docker compose exec app php artisan ecommerce:reindex-catalog` |
| Blank page or `Vite manifest not found` on `:8000` | Run the Step 4 frontend build command under Option B (or `make assets`) |
| `:8000` stops loading assets after stopping Vite | Delete the leftover `public/hot` file |
| Password rejected after editing `DB_PASSWORD` / `MONGODB_PASSWORD` | Passwords are applied when volumes are first created; reset with `docker compose --profile dev --profile observability down -v` (deletes data) or update the user inside the DB |
