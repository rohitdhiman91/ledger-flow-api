# syntax=docker/dockerfile:1.7

# ---------- Stage 1: composer install (cacheable, source-free) ----------
FROM composer:2 AS vendor

WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
# Platform extensions (ext-bcmath, ext-intl, …) are present in the runtime
# stage, not here. --ignore-platform-reqs tells Composer to resolve packages
# without checking them; the runtime stage's PHP binary is the source of
# truth for the actual platform.
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction \
        --ignore-platform-reqs


# ---------- Stage 2: runtime ----------
FROM php:8.4-cli-bookworm AS runtime

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1

# System libraries + PHP extensions required by the app:
#   - bcmath        Money VO arithmetic at scale 4
#   - intl          Symfony Validator's Currency constraint
#   - pdo_mysql     Doctrine driver for MariaDB
#   - opcache       production bytecode cache
#   - zip           composer dependency hydration
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu-dev \
        libzip-dev \
        zlib1g-dev \
        unzip \
        git; \
    docker-php-ext-configure intl; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        pdo_mysql \
        opcache \
        zip; \
    rm -rf /var/lib/apt/lists/*

# Production-tuned opcache. validate_timestamps=0 means cache busts only on
# image rebuild — correct for immutable container deploys.
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.enable_cli=0'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.interned_strings_buffer=16'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=0'; \
    } > /usr/local/etc/php/conf.d/opcache.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY --from=vendor /app/vendor ./vendor
COPY . .

RUN composer dump-autoload --classmap-authoritative --no-dev \
    && mkdir -p var/cache var/log var/share \
    && chown -R www-data:www-data var

USER www-data
EXPOSE 8000

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
