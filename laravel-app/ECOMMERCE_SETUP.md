# E-Commerce Modular Monolith — Local Ubuntu Setup Guide

This platform runs inside `laravel-app` (**Laravel 13.17 / PHP 8.3+**) without breaking any existing URL shortener, token bucket rate limiter, or circuit breaker features.

---

## 1. One-Time Ubuntu Host Prerequisite (Elasticsearch)
    sudo sysctl -w vm.max_map_count=262144
    echo "vm.max_map_count=262144" | sudo tee -a /etc/sysctl.conf

---

## 2. Environment Configuration
    cd laravel-app
    cp .env.example .env

Set optional secrets in `.env`:
- `SENTRY_LARAVEL_DSN` & `VITE_SENTRY_DSN` (Sentry cloud free tier DSN)
- `STRIPE_WEBHOOK_SECRET`, `BKASH_WEBHOOK_SECRET`, `SSLCOMMERZ_WEBHOOK_SECRET`
- `METRICS_BEARER_TOKEN` (optional token for `/metrics`)

---

## 3. Boot Core Stack (RAM-Efficient Default Profile)
Build the shared PHP image once, then start all core services:

    docker compose build app
    docker compose up -d

Services started:
- **Nginx Reverse Proxy** (`http://localhost:8080`) with `limit_req` zones routing `/api`, `/store`, `/admin`, `/metrics`, and preserving `/`, `/demo/*`, `/{shortCode}`
- **PHP-FPM** (`app`), **Redis Queue Worker** (`queue`), **Scheduler** (`scheduler`)
- **Dedicated RabbitMQ Workers**:
  - `es-worker` (Elasticsearch catalog sync)
  - `etl-worker` (`analytics_dw` ETL)
  - `notification-worker` (Email/SMS/PDF invoices)
- **PostgreSQL 15 + `pgvector`** (`pgvector/pgvector:pg15`) hosting 3 isolated DBs:
  - `core_db` (Users, Refresh Tokens, RBAC, Carts, Warehouses, Inventory, Orders, Payments, Coupons, Idempotency Keys)
  - `catalog_db` (Categories, Products, SKU Variants, `JSONB` attributes, `pgvector` `embedding vector(1536)` + HNSW index)
  - `analytics_dw` (Star schema: `dim_dates`, `dim_products`, `dim_warehouses`, `dim_customers`, `fact_sales`, `fact_cart_events`)
- **Redis 7** (JWT blocklist, Cart store, atomic Lua flash-sale script, distributed locks)
- **Elasticsearch 8** (`http://localhost:9200`)
- **RabbitMQ 3.13** (`amqp://localhost:5672`, Management UI `http://localhost:15672`, Prometheus metrics `:15692`)

---

## 4. Bootstrap Keys & Multi-DB Migrations
Run inside the `app` container so everything uses the container's PHP 8.3 & extensions:

    docker compose exec app php artisan key:generate
    docker compose exec app php artisan jwt:secret
    docker compose exec app php artisan ecommerce:migrate

Verify `pgvector` is active in `catalog_db`:

    docker compose exec postgres psql -U postgres -d catalog_db -c "\dx"

---

## 5. Optional Profiles

### Full Observability Stack (`fluent-bit`, `kibana`, `prometheus`, `grafana`, `alertmanager`, exporters)
    docker compose --profile observability up -d

- **Grafana:** `http://localhost:3001` (`admin` / `admin123`) — pre-provisioned dashboard: *E-Commerce Modular Monolith Overview*
- **Prometheus:** `http://localhost:9090` (alert rules: `docker/observability/prometheus/alert_rules.yml`)
- **Alertmanager:** `http://localhost:9093`
- **Kibana:** `http://localhost:5601` (index pattern: `logs-laravel-*`)

### Vue 3 HMR Dev Server
    docker compose --profile dev up -d node

Runs Vite on `http://localhost:5173`.

---

## 6. Run Tests & Useful Commands
    # Backend tests
    docker compose exec app php artisan test

    # Tail logs from API & workers
    docker compose logs -f app queue es-worker etl-worker notification-worker

    # Restart workers after code changes
    docker compose restart queue es-worker etl-worker notification-worker

    # Stop containers (keeps database volumes)
    docker compose down

    # Stop containers and wipe volumes (fresh reset)
    docker compose down -v
