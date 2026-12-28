# Stage 1: Install Composer dependencies
FROM composer:2.8 AS vendor
WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-plugins \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-req=ext-sockets

# Stage 2: Build Vue 3 + Tailwind CSS frontend assets
FROM node:22-alpine AS frontend
WORKDIR /app

COPY package.json package-lock.json* ./
RUN npm ci || npm install
COPY vite.config.ts ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# Stage 3: Production PHP-FPM runtime
FROM php:8.4-fpm-alpine AS runtime
WORKDIR /var/www/html

# Install system dependencies and required PHP extensions
# - bcmath: required by Base62TokenRangeService::scramble() and precise money calculations
# - pcntl: required for graceful queue worker / AMQP consumer shutdown
# - sockets: required by php-amqplib for RabbitMQ AMQP connections
# - redis: required for Cache, Queue, Rate Limiter, JWT blocklist, Cart store, Flash-sale Lua locks
# - pdo_mysql / pdo_pgsql: database drivers (multi-DB PostgreSQL setup)
RUN apk add --no-cache \
        libpq-dev \
        icu-dev \
        libzip-dev \
        linux-headers \
        $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        sockets \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS linux-headers

# Production OPcache & PHP-FPM tuning (includes /status for php-fpm-exporter)
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=256'; \
        echo 'opcache.interned_strings_buffer=32'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'memory_limit=256M'; \
        echo 'upload_max_filesize=20M'; \
        echo 'post_max_size=25M'; \
        echo 'expose_php=Off'; \
    } > /usr/local/etc/php/conf.d/production.ini \
    && printf '[www]\npm.status_path = /status\n' > /usr/local/etc/php-fpm.d/zz-status.conf

# Copy application code, built vendor directory, and compiled frontend assets
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=frontend --chown=www-data:www-data /app/public/build ./public/build

# Ensure writable directories for Laravel logs, cache, and sessions
RUN mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

USER www-data

EXPOSE 9000

CMD ["php-fpm"]
