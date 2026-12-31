#!/usr/bin/env bash
# One-time local setup. Safe to re-run: existing values are kept, only missing ones are added.
#   - .env with random secrets (from .env.example)
#   - RS256 key pair for auth-service (infra/keys)
#   - self-signed TLS certificate for the edge (infra/certs)
#   - MongoDB replica-set key file (infra/mongo/keyfile)
#   - object-store S3 credentials file (infra/object-store/s3.json)
set -euo pipefail
cd "$(dirname "$0")/.."

command -v openssl >/dev/null || { echo "openssl is required" >&2; exit 1; }

[[ -f .env ]] || cp .env.example .env

rand_hex() { openssl rand -hex "${1:-24}"; }
app_key()  { echo "base64:$(openssl rand -base64 32)"; }
fernet()   { openssl rand -base64 32 | tr '+/' '-_'; }

# set_if_empty KEY VALUE: adds KEY when absent, fills it when empty, keeps it otherwise.
set_if_empty() {
  local key=$1 value=$2
  if grep -qE "^${key}=" .env; then
    if grep -qE "^${key}=$" .env; then
      local tmp; tmp=$(mktemp)
      awk -v k="$key" -v v="$value" 'BEGIN{FS=OFS="="} $1==k && $2=="" {print k "=" v; next} {print}' .env > "$tmp" && mv "$tmp" .env
    fi
  else
    printf '%s=%s\n' "$key" "$value" >> .env
  fi
}

# Copy any key that exists in .env.example but not in .env (for upgrades), keeping its default.
while IFS= read -r line; do
  [[ $line =~ ^([A-Z0-9_]+)= ]] || continue
  key=${BASH_REMATCH[1]}
  grep -qE "^${key}=" .env || printf '%s\n' "$line" >> .env
done < .env.example

for k in INTERNAL_SERVICE_TOKEN GATEWAY_BYPASS_TOKEN REDIS_PASSWORD RABBITMQ_PASSWORD POSTGRES_SUPERUSER_PASSWORD \
         AUTH_DB_PASSWORD INVENTORY_DB_PASSWORD PAYMENT_DB_PASSWORD AIRFLOW_DB_PASSWORD ANALYTICS_DB_PASSWORD \
         MYSQL_ROOT_PASSWORD CART_ORDER_DB_PASSWORD MONGO_ROOT_PASSWORD CATALOG_DB_PASSWORD \
         STRIPE_WEBHOOK_SECRET BKASH_WEBHOOK_SECRET SSLCOMMERZ_STORE_PASSWORD SSLCOMMERZ_WEBHOOK_SECRET \
         LAKE_S3_SECRET_KEY AIRFLOW_SECRET_KEY AIRFLOW_ADMIN_PASSWORD GRAFANA_ADMIN_PASSWORD; do
  set_if_empty "$k" "$(rand_hex)"
done
set_if_empty REFRESH_GRACE_ENCRYPTION_KEY "$(rand_hex 32)"
set_if_empty AIRFLOW_FERNET_KEY "$(fernet)"
for k in CART_ORDER_APP_KEY INVENTORY_APP_KEY PAYMENT_APP_KEY NOTIFICATION_APP_KEY; do
  set_if_empty "$k" "$(app_key)"
done
chmod 600 .env

./scripts/generate-keys.sh
./scripts/generate-certs.sh

if [[ ! -s infra/mongo/keyfile ]]; then
  openssl rand -base64 756 > infra/mongo/keyfile
  chmod 644 infra/mongo/keyfile   # the container copies it and narrows it to 400 for mongod
  echo "Wrote infra/mongo/keyfile"
fi

# shellcheck disable=SC1091
set -a; source .env; set +a
cat > infra/object-store/s3.json <<JSON
{
  "identities": [
    {
      "name": "lake",
      "credentials": [ { "accessKey": "${LAKE_S3_ACCESS_KEY}", "secretKey": "${LAKE_S3_SECRET_KEY}" } ],
      "actions": ["Admin", "Read", "List", "Tagging", "Write"]
    }
  ]
}
JSON
chmod 644 infra/object-store/s3.json

# RabbitMQ imports its definitions at boot, and a node that imports definitions does not create
# RABBITMQ_DEFAULT_USER. So the broker account is written here as a second definitions file, next to
# the committed topology. RabbitMQ's default scheme: base64(salt(4 bytes) + sha256(salt + password)).
[[ ${RABBITMQ_USER} =~ ^[A-Za-z0-9._-]+$ ]] || { echo "RABBITMQ_USER may only contain letters, digits, '.', '_' and '-'" >&2; exit 1; }
work=$(mktemp -d)
openssl rand 4 > "$work/salt"
{ cat "$work/salt"; printf '%s' "${RABBITMQ_PASSWORD}"; } | openssl dgst -sha256 -binary > "$work/hash"
rabbit_hash=$(cat "$work/salt" "$work/hash" | openssl base64 -A)
rm -rf "$work"
cat > infra/rabbitmq/users.json <<JSON
{
  "users": [
    { "name": "${RABBITMQ_USER}", "password_hash": "${rabbit_hash}",
      "hashing_algorithm": "rabbit_password_hashing_sha256", "tags": ["administrator"], "limits": {} }
  ],
  "vhosts": [ { "name": "/" } ],
  "permissions": [ { "user": "${RABBITMQ_USER}", "vhost": "/", "configure": ".*", "write": ".*", "read": ".*" } ]
}
JSON
chmod 644 infra/rabbitmq/users.json

# Local-only tags for images this machine already has, so `up` does not pull them again.
retag() { docker image inspect "$2" >/dev/null 2>&1 || { docker image inspect "$1" >/dev/null 2>&1 && docker tag "$1" "$2" && echo "Tagged $1 as $2"; } || true; }
if command -v docker >/dev/null; then
  retag redis:alpine redis:8.10-alpine
  retag nginx:alpine nginx:1.31-alpine
  retag rabbitmq:4-management rabbitmq:4.4-management
fi

echo ".env is ready. Next: docker compose up -d --build   (or: make up)"
