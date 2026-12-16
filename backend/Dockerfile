FROM composer:2 AS composer-bin

FROM php:8.2-fpm-bookworm AS app

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql opcache pcntl zip \
    && pecl install redis-6.3.0 </dev/null \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN --mount=type=cache,id=zalo-bridge-composer,target=/tmp/composer-cache,sharing=locked \
    export COMPOSER_CACHE_DIR=/tmp/composer-cache COMPOSER_MAX_PARALLEL_HTTP=4; \
    for attempt in 1 2 3; do \
        composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --no-progress && break; \
        status=$?; \
        if [ "$status" -ne 100 ] || [ "$attempt" -eq 3 ]; then exit "$status"; fi; \
        echo "Composer download failed, retrying (attempt $((attempt + 1)) of 3)." >&2; \
        sleep "$((attempt * 5))"; \
    done

COPY . .
COPY docker/miniapp-uploads.ini /usr/local/etc/php/conf.d/
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data bootstrap/cache storage

USER www-data
CMD ["php-fpm", "-F"]

FROM nginx:1.28-alpine AS nginx

COPY public/ /var/www/html/public/
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
