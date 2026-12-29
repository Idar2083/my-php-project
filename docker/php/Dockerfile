FROM php:8.4-fpm AS base

WORKDIR /var/www/app

# System dependencies
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
    bash \
    git \
    tzdata \
    curl \
    ca-certificates \
    libfcgi-bin \
    zip \
    unzip \
    libicu-dev \
    libpq-dev \
    libzip-dev \
    librabbitmq-dev \
 && rm -rf /var/lib/apt/lists/*

# PHP extension installer
COPY --from=mlocati/php-extension-installer:2.11.12 \
    /usr/bin/install-php-extensions \
    /usr/local/bin/

# PHP extensions
RUN docker-php-ext-install \
        intl \
        opcache \
        pdo_pgsql \
        zip \
        sockets

# PECL extensions
RUN install-php-extensions \
        redis-6.3.0 \
        amqp-2.2.0

# Copy Composer binary from official image
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Default PHP-FPM configuration (can be overridden with volumes)
COPY docker/php/conf/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/php/conf/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/conf/www.conf /usr/local/etc/php-fpm.d/www.conf


# === DEV ===
FROM base AS dev

ENV APP_ENV=dev \
APP_DEBUG=1 \
COMPOSER_HOME=/tmp/composer

ARG HOST_UID=1000
ARG HOST_GID=1000

# Xdebug only for dev
RUN install-php-extensions xdebug-3.5.3 pcntl

COPY docker/php/conf/xdebug.ini /usr/local/etc/php/conf.d/xdebug.ini
COPY docker/php/conf/xdebug-profile.ini /usr/local/etc/php/profile.d/xdebug.ini

# Fix permissions for local dev
RUN groupmod -o -g "${HOST_GID}" www-data \
 && usermod -o -u "${HOST_UID}" -g "${HOST_GID}" www-data \
 && mkdir -p /tmp/composer \
 && chown -R www-data:www-data /tmp/composer \
 && install -d -m 0750 -o www-data -g www-data /var/www/app/storage/profiles

USER www-data

CMD ["php-fpm"]


# === BUILD ===
FROM base AS build

ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_HOME=/tmp/composer

COPY app/composer.json app/composer.lock ./
RUN composer install --no-dev --prefer-dist --no-progress --no-interaction --no-scripts

COPY app .

# Laravel optimization
RUN composer dump-autoload --optimize --no-dev
RUN php artisan package:discover --ansi
RUN composer openapi


# === PROD ===
FROM base AS prod

ENV APP_ENV=production APP_DEBUG=0

# Background workers require pcntl; scheduler sessions also require posix.
RUN docker-php-ext-install pcntl \
    && php -r 'exit(extension_loaded("pcntl") && function_exists("pcntl_async_signals") && function_exists("posix_setsid") ? 0 : 1);'

COPY --from=build /var/www/app /var/www/app
COPY docker/php/entrypoint.prod.sh /usr/local/bin/entrypoint.prod.sh
COPY docker/php/entrypoint.worker.sh /usr/local/bin/entrypoint.worker.sh
COPY docker/php/scheduler.php /usr/local/bin/scheduler.php

RUN chmod +x /usr/local/bin/entrypoint.prod.sh /usr/local/bin/entrypoint.worker.sh \
    && mkdir -p \
        /var/www/app/storage/framework/cache \
        /var/www/app/storage/framework/sessions \
        /var/www/app/storage/framework/views \
        /var/www/app/storage/logs \
        /var/www/app/bootstrap/cache \
    && chown -R www-data:www-data /var/www/app

USER www-data

ENTRYPOINT ["/usr/local/bin/entrypoint.prod.sh"]

CMD ["php-fpm"]


# === CI ===
FROM base AS ci

RUN apt-get update \
 && apt-get install -y --no-install-recommends postgresql-client \
 && rm -rf /var/lib/apt/lists/*

# Catalog concurrency tests use asynchronous pg_send_query alongside PDO.
RUN docker-php-ext-install pgsql

ENV APP_ENV=testing \
    APP_DEBUG=1 \
    COMPOSER_HOME=/tmp/composer

COPY app/composer.json app/composer.lock ./

RUN mkdir -p /tmp/composer \
 && composer install \
        --prefer-dist \
        --no-progress \
        --no-interaction \
        --no-scripts

COPY app ./