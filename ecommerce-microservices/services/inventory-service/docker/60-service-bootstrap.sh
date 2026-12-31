#!/bin/sh
# Runs before the container's command (serversideup entrypoint.d hook).
# The API container migrates (and optionally seeds) its OWN database;
# worker containers set RUN_MIGRATIONS=false and wait for the API to be healthy.
set -e
cd /var/www/html

if [ -z "$APP_KEY" ]; then
  echo "APP_KEY is not set" >&2
  exit 1
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
  echo "[bootstrap] waiting for database ${DB_HOST}:${DB_PORT:-5432}"
  i=0
  until php -r 'try{new PDO("pgsql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT")?:5432).";dbname=".getenv("DB_DATABASE"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));}catch(Throwable $e){exit(1);}'; do
    i=$((i+1)); [ $i -gt 60 ] && { echo "database not reachable" >&2; exit 1; }
    sleep 2
  done
  php artisan migrate --force --no-interaction
  if [ "${SEED_ON_BOOT:-false}" = "true" ]; then
    php artisan db:seed --force --no-interaction
  fi
fi

php artisan config:cache
php artisan route:cache
