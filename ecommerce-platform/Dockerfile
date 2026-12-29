# syntax=docker/dockerfile:1.7
#
# Multi-target image for the e-commerce platform.
#
#   docker build --target app -t ecommerce-platform-app .   # PHP-FPM, queue workers, scheduler, consumers
#   docker build --target web -t ecommerce-platform-web .   # Nginx with the compiled storefront baked in
#
# Both targets come from the same source tree, so a release is one commit -> two
# immutable images. Nothing is bind-mounted in production.

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22

# -----------------------------------------------------------------------------
# base: PHP-FPM runtime with the extensions the app needs
# -----------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-alpine AS base
WORKDIR /var/www/html

# bcmath  - exact money arithmetic        intl     - number/currency formatting
# opcache - production bytecode cache     pcntl    - graceful worker shutdown (SIGTERM)
# pdo_pgsql - PostgreSQL (core, analytics)  sockets - php-amqplib (RabbitMQ)
# zip     - Composer dist installs        redis    - cache, queue, locks, rate limiter, JWT blocklist
# mongodb - MongoDB (product catalogue)
RUN apk add --no-cache libpq icu-libs libzip fcgi tini \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libpq-dev icu-dev libzip-dev openssl-dev linux-headers \
    && docker-php-ext-install -j"$(nproc)" bcmath intl opcache pcntl pdo_pgsql sockets zip \
    && pecl install redis mongodb \
    && docker-php-ext-enable redis mongodb \
    && apk del .build-deps \
    && rm -rf /tmp/pear

COPY docker/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf
COPY --chmod=0755 docker/php/php-fpm-healthcheck /usr/local/bin/php-fpm-healthcheck

# -----------------------------------------------------------------------------
# vendor: production Composer dependencies, resolved against the real runtime
# -----------------------------------------------------------------------------
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --no-scripts \
        --no-autoloader \
        --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

# -----------------------------------------------------------------------------
# frontend: Vue 3 storefront + admin SPA
# -----------------------------------------------------------------------------
FROM node:${NODE_VERSION}-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
ARG VITE_SENTRY_DSN=""
ARG VITE_SENTRY_TRACES_SAMPLE_RATE="0.1"
ENV VITE_SENTRY_DSN=${VITE_SENTRY_DSN} VITE_SENTRY_TRACES_SAMPLE_RATE=${VITE_SENTRY_TRACES_SAMPLE_RATE}
RUN npm run build \
    # Source maps are for Sentry uploads in CI, never for public serving.
    && find public/build -name '*.map' -delete

# -----------------------------------------------------------------------------
# app: the PHP image (FPM by default; queue/scheduler/consumers override CMD)
# -----------------------------------------------------------------------------
FROM base AS app

ARG APP_VERSION=dev
ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_VERSION=${APP_VERSION} \
    LOG_CHANNEL=stderr_json \
    LOG_LEVEL=info \
    PHP_FPM_MAX_CHILDREN=20 \
    SENTRY_RELEASE=${APP_VERSION}

COPY --chown=www-data:www-data --from=vendor /var/www/html /var/www/html
COPY --chown=www-data:www-data --from=frontend /app/public/build /var/www/html/public/build
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/entrypoint

RUN rm -rf tests docker node_modules .env .env.* storage/logs/* bootstrap/cache/*.php \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 9000

HEALTHCHECK --interval=10s --timeout=3s --start-period=20s --retries=3 CMD ["php-fpm-healthcheck"]

ENTRYPOINT ["/sbin/tini", "--", "entrypoint"]
CMD ["php-fpm"]

# -----------------------------------------------------------------------------
# web: Nginx serving static assets and proxying PHP to the app service
# -----------------------------------------------------------------------------
FROM nginx:1.27-alpine AS web
# Rendered to /etc/nginx/conf.d/default.conf by the image's envsubst step.
ENV NGINX_ENVSUBST_FILTER=^NGINX_ \
    NGINX_ENTRYPOINT_LOCAL_RESOLVERS=1 \
    NGINX_TRUSTED_PROXIES=127.0.0.1/32
RUN rm /etc/nginx/conf.d/default.conf
COPY docker/nginx/templates/ /etc/nginx/templates/
COPY --from=app /var/www/html/public /var/www/html/public
HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD ["wget", "-qO-", "http://127.0.0.1/nginx-health"]
