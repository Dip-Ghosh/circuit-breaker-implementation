#!/bin/sh
# Container entrypoint shared by every role (fpm, queue, scheduler, consumers).
set -eu

cd /var/www/html

if [ "${APP_ENV:-production}" = "production" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo "FATAL: APP_KEY is not set." >&2
        exit 1
    fi
    if [ -z "${JWT_SECRET:-}" ]; then
        echo "FATAL: JWT_SECRET is not set." >&2
        exit 1
    fi

    # docker-compose.yml has local defaults (secret / guest / no Redis
    # password) so a laptop works with no setup. Refuse them in production.
    case "${DB_PASSWORD:-}" in
        "" | secret | null)
            echo "FATAL: set a real DB_PASSWORD in .env for production." >&2
            exit 1 ;;
    esac
    if [ -z "${MONGODB_URI:-}" ]; then
        case "${MONGODB_PASSWORD:-}" in
            "" | secret | null)
                echo "FATAL: set a real MONGODB_PASSWORD (or MONGODB_URI) in .env for production." >&2
                exit 1 ;;
        esac
    fi
    case "${REDIS_PASSWORD:-}" in
        "" | null)
            echo "FATAL: set REDIS_PASSWORD in .env for production." >&2
            exit 1 ;;
    esac
    if [ "${RABBITMQ_ENABLED:-false}" = "true" ]; then
        case "${RABBITMQ_PASSWORD:-}" in
            "" | guest | null)
                echo "FATAL: set a real RABBITMQ_PASSWORD in .env for production." >&2
                exit 1 ;;
        esac
    fi

    # Build the framework caches from the real runtime environment.
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
fi

# Only ONE role should migrate (the release/migrate job in compose).
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan ecommerce:migrate --no-interaction
fi

exec "$@"
