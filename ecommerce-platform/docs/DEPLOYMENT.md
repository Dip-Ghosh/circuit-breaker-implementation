# Deployment runbook

This guide covers the single-host Docker Compose deployment. Production uses the same `docker-compose.yml` as development: only `.env` is different. The same images run unchanged on Kubernetes, ECS or Nomad: the [roles](#process-roles) below map one-to-one to deployments.

## 1. Before the first deploy

### Host

- Docker Engine 24+ with Compose v2. Minimum 4 vCPU and 8 GB RAM for the full stack; Elasticsearch alone takes about 1.5 GB.
- `sudo sysctl -w vm.max_map_count=262144` (persist it in `/etc/sysctl.conf`) for Elasticsearch.
- TLS terminates **in front of** the stack: a cloud load balancer, Cloudflare, or a Caddy/Traefik/Nginx proxy on the host. The `nginx` container speaks plain HTTP on `APP_PORT` (set it to `80`).

### Secrets

Copy `.env.production.example` to `.env` next to `docker-compose.yml` on the host (`chmod 600`), or load the same keys from your secret manager. Fill in **every** empty value. With `APP_ENV=production`, the containers refuse to start if `APP_KEY` or `JWT_SECRET` is empty, or if a database, Redis or RabbitMQ password is missing or still a local default (`secret`, `guest`).

| Key | How to generate |
| --- | --- |
| `APP_KEY` | `echo "base64:$(openssl rand -base64 32)"` |
| `JWT_SECRET` | `openssl rand -base64 48` |
| `DB_PASSWORD`, `DB_CATALOG_PASSWORD`, `DB_ANALYTICS_PASSWORD` | `openssl rand -hex 32` (same value when all three databases share one server and user) |
| `REDIS_PASSWORD`, `RABBITMQ_PASSWORD`, `METRICS_BEARER_TOKEN` | `openssl rand -hex 32` |
| `STRIPE_WEBHOOK_SECRET`, `BKASH_WEBHOOK_SECRET`, `SSLCOMMERZ_WEBHOOK_SECRET` | From each gateway's dashboard. **An empty secret rejects that gateway's webhooks.** |
| `SENTRY_LARAVEL_DSN` | From Sentry (optional, strongly recommended) |

Set `APP_URL` to the public `https://` address. Links and asset URLs follow its scheme.

**Never** change `APP_KEY` or `JWT_SECRET` on a running system without planning for it. A new `JWT_SECRET` logs everyone out. A new `APP_KEY` makes encrypted data unreadable.

### Load balancer in front?

If a load balancer or reverse proxy sets `X-Forwarded-For`, set `NGINX_TRUSTED_PROXIES` to its CIDR, for example `10.0.0.0/16`. Leave it unset when clients connect to `nginx` directly. Trusting anyone else would let clients forge their IP and dodge rate limits.

### Images

CI pushes `ghcr.io/<owner>/ecommerce-platform-app:sha-<commit>` and `...-web:sha-<commit>` on every merge to `main`. Always deploy a `sha-` tag, never `latest`, so that a rollback is a one-line change. Set both in `.env`:

```bash
APP_IMAGE=ghcr.io/<owner>/ecommerce-platform-app:sha-abc123def456
WEB_IMAGE=ghcr.io/<owner>/ecommerce-platform-web:sha-abc123def456
```

To build them on the host instead: `make images` (builds the two `Dockerfile` targets and tags them with these names).

## 2. First deploy

```bash
make deploy                       # docker compose pull, then up -d --no-build --wait
docker compose logs migrate       # "All 3 isolated databases migrated successfully."
curl -fsS http://localhost/health/ready   # {"status":"ok", ...}
```

Start-up order: `postgres` and `redis` become healthy → `migrate` runs and exits 0 (it also creates the roles; demo data is never seeded in production) → `app` and the workers start → `nginx` starts once `app` is healthy.

The `dev` and `observability` profiles never start unless you name them, so production runs only the services it needs.

Then, once:

```bash
P="docker compose"

# The first Super Admin (password from a hidden prompt; never on the command line)
$P exec app php artisan ecommerce:create-admin you@yourcompany.com --name="Your Name"

# Build the search index (until then, search uses the MongoDB fallback)
$P exec app php artisan ecommerce:reindex-catalog
```

Other staff: `ecommerce:create-admin someone@yourcompany.com --role="Order/Warehouse Manager"`. Running it again for an existing account changes the role and revokes all of that person's sessions.

Point each payment gateway's webhook at `https://<your-domain>/api/v1/payments/webhooks/{stripe|bkash|sslcommerz}`. The signature goes in the `X-Webhook-Signature` header.

## 3. Routine deploys

```bash
# In .env: APP_IMAGE=...:sha-<new>  WEB_IMAGE=...:sha-<new>
make deploy
```

The `migrate` job runs again first, and `app` and the workers wait for it. Write migrations that are **backwards compatible** with the previous release (add columns, backfill, then remove in a later release), so the old code keeps working while the new code rolls out and a rollback never needs a down-migration.

Workers receive SIGTERM and get 60 seconds to finish the current job. Nginx picks up new `app` containers within 10 seconds, without a restart.

### Rollback

Set `APP_IMAGE` and `WEB_IMAGE` in `.env` back to the previous `sha-` tags and run `make deploy` again. Thanks to backwards-compatible migrations, the database stays as it is.

### Maintenance mode

```bash
$P exec app php artisan down --retry=60 --secret="<bypass-token>"   # visit /<bypass-token> to get in
$P exec app php artisan up
```

## 4. Process roles

| Service | Command | Replicas | Notes |
| --- | --- | --- | --- |
| `nginx` | Nginx (`web` image) | 1+ | Stateless |
| `app` | `php-fpm` | `APP_REPLICAS` (2) | Stateless. Tune `PHP_FPM_MAX_CHILDREN` ≈ (container memory − 128 MB) ÷ 60 MB |
| `queue` | `queue:work redis` | `QUEUE_REPLICAS` (2) | Scale on queue depth |
| `scheduler` | `schedule:work` | **exactly 1** | Tasks also use `onOneServer()` as a safety net |
| `es-worker`, `etl-worker`, `notification-worker` | `rabbitmq:consume <queue>` | 1+ each | Scale on `rabbitmq_queue_depth` |
| `migrate` | `ecommerce:migrate --seed` | one-shot | Runs on every deploy. Seeds roles only in production |

## 5. Monitoring

- **Probes:** `/up` (liveness: the process is alive) and `/health/ready` (readiness: all three databases, cache and Redis; returns 503 on failure). Point the load balancer health check at `/health/ready`.
- **Metrics:** scrape `/metrics` with `Authorization: Bearer $METRICS_BEARER_TOKEN`. In Prometheus, add `authorization: { credentials: <token> }` to the `laravel-app` job in `docker/observability/prometheus/prometheus.yml`. Alert rules ship in `alert_rules.yml`.
- **Logs:** every container logs JSON to stdout/stderr, rotated by Docker (5 × 20 MB). Ship them with your log agent (Fluent Bit, Vector, CloudWatch, Loki). Search by `request_id` to follow one request through every line it wrote.
- **Errors:** Sentry, tagged with the release (`APP_VERSION` = image tag).

The observability stack (`docker compose --profile observability up -d`) (Prometheus, Grafana, Alertmanager, Kibana and exporters) can run next to production on a separate host.

## 6. Backups and restore

PostgreSQL (`core_db`, `analytics_dw`) and MongoDB (`catalog_db`) hold everything that matters: back up both. Redis holds carts, sessions and locks (rebuildable). Elasticsearch is rebuilt from MongoDB. RabbitMQ holds in-flight events only.

```bash
# Nightly, from cron on the host. Keep copies off the host (S3/GCS with lifecycle rules).
for db in core_db analytics_dw; do
  $P exec -T postgres pg_dump -U "$DB_USERNAME" -Fc "$db" > "backup-$db-$(date +%F).dump"
done
$P exec -T mongodb mongodump --username "$MONGODB_USERNAME" --password "$MONGODB_PASSWORD" \
  --authenticationDatabase admin --db catalog_db --archive --gzip > "backup-catalog_db-$(date +%F).archive.gz"

# Restore one database (stop app + workers first)
$P stop app queue scheduler es-worker etl-worker notification-worker
$P exec -T postgres pg_restore -U "$DB_USERNAME" -d core_db --clean --if-exists < backup-core_db-YYYY-MM-DD.dump
$P exec -T mongodb mongorestore --username "$MONGODB_USERNAME" --password "$MONGODB_PASSWORD" \
  --authenticationDatabase admin --nsInclude 'catalog_db.*' --drop --archive --gzip < backup-catalog_db-YYYY-MM-DD.archive.gz
$P up -d
$P exec app php artisan ecommerce:reindex-catalog
```

**Test a restore every quarter.** A backup you have never restored is not a backup.

For larger shops, move PostgreSQL to a managed service (RDS, Cloud SQL, Azure Flexible Server) with point-in-time recovery, MongoDB to Atlas or a three-node replica set (set `MONGODB_URI`), and use managed Redis. Only `DB_*`, `MONGODB_*` and `REDIS_*` change.

## 7. Incident checklist

| Symptom | First checks |
| --- | --- |
| `/health/ready` returns 503 | The JSON names the failing dependency. `$P ps`, then `$P logs <service>` |
| Search slow but working | Circuit breaker open: Elasticsearch is down and search is on the MongoDB fallback. Check `$P logs elasticsearch`, then `ecommerce:reindex-catalog` |
| Many 429s | Real traffic or an attack? Check the Nginx logs by IP. Tune `config/rate_limiter.php` presets or the Nginx zones |
| Orders stuck in PENDING | Payment webhooks failing. Check the gateway dashboard and the webhook secret. `ecommerce:reconcile-payments` runs every 15 minutes |
| Queue backlog | `rabbitmq_queue_depth` in Grafana. Scale the matching worker, then check its dead-letter queue (`*.dlq`) |
| A user must be locked out now | Admin → ban user (revokes every session instantly), or `ecommerce:create-admin <email> --role=Customer` to demote |

## 8. Security checklist

- [ ] `APP_DEBUG=false`, `APP_ENV=production` (the image defaults)
- [ ] Every secret in `.env` set; the file is `chmod 600` and not in git
- [ ] TLS at the edge; `APP_URL` is `https://`; HSTS on (`SECURITY_HSTS_ENABLED=true`)
- [ ] `NGINX_TRUSTED_PROXIES` matches your load balancer (or is unset)
- [ ] `METRICS_BEARER_TOKEN` set
- [ ] PostgreSQL, MongoDB, Redis, Elasticsearch and RabbitMQ are **not** published to the internet (they bind to `127.0.0.1`; keep `FORWARD_BIND` unset)
- [ ] Demo accounts absent (`admin@example.com` must not exist)
- [ ] Off-host database backups running and a restore tested
- [ ] Dependabot PRs and `composer audit` / `npm audit` results reviewed weekly
