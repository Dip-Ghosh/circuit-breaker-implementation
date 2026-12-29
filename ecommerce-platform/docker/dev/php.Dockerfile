# Development PHP image: PHP 8.4 CLI + Composer, with the same extensions as
# the production image. Code is bind-mounted, so edits show up immediately
# (no OPcache timestamp caching) and dev dependencies such as PHPUnit work.
FROM php:8.4-cli-alpine

RUN apk add --no-cache libpq-dev icu-dev libzip-dev openssl-dev linux-headers $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" bcmath intl pcntl pdo_pgsql sockets zip \
    && pecl install redis mongodb \
    && docker-php-ext-enable redis mongodb \
    && apk del $PHPIZE_DEPS linux-headers

COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
