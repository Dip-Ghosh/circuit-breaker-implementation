# syntax=docker/dockerfile:1
# One image per service; the same image runs the HTTP API (nginx + PHP-FPM on
# :8080) and, with `php artisan messaging:work` as the command, the worker.
FROM serversideup/php:8.4-fpm-nginx-alpine

USER root
RUN install-php-extensions sockets bcmath intl
COPY --chmod=755 docker/60-service-bootstrap.sh /etc/entrypoint.d/60-service-bootstrap.sh
USER www-data

WORKDIR /var/www/html
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY --chown=www-data:www-data . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && rm -rf tests storage/logs/*.log

ENV PHP_OPCACHE_ENABLE=1 \
    LOG_CHANNEL=stderr \
    SSL_MODE=off \
    HEALTHCHECK_PATH=/health/live
