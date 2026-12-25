# syntax=docker/dockerfile:1.7
# PHP 8.6 image for web, queue consumers and CI. Pinned by digest (ADR-0011).
FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer

FROM php:8.6.1-fpm-trixie@sha256:cc26e15a96c62e9851b836c8f4ebf275092f6c0ae7205b0b768dbb281396b7e7 AS base
ARG PHPREDIS_VERSION=6.4.0
ARG PHPREDIS_SHA256=0b4d88ac48a6a895d4875a872bd0634371949797b789aa4dadc76efaf8ed5ea8
# OPcache is compiled into PHP since 8.5, so it is not in the extension list.
# mbstring is not compiled into the 8.6 base image; Laravel requires it.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libpq-dev libicu-dev libzip-dev libonig-dev unzip git; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip pcntl bcmath mbstring; \
    # The PHP 8.6 images ship without pecl: build phpredis from its release tag, checksum pinned.
    curl -fsSL -o /tmp/redis.tar.gz "https://github.com/phpredis/phpredis/archive/refs/tags/${PHPREDIS_VERSION}.tar.gz"; \
    echo "${PHPREDIS_SHA256}  /tmp/redis.tar.gz" | sha256sum -c -; \
    docker-php-source extract; \
    mkdir -p /usr/src/php/ext/redis; \
    tar xzf /tmp/redis.tar.gz -C /usr/src/php/ext/redis --strip-components=1; \
    docker-php-ext-install -j"$(nproc)" redis; \
    docker-php-source delete; \
    apt-get purge -y --auto-remove libicu-dev libzip-dev libonig-dev; \
    apt-get install -y --no-install-recommends libicu76 libzip5 libpq5 libonig5; \
    rm -rf /var/lib/apt/lists/* /tmp/redis.tar.gz
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY deploy/docker/php/php.ini /usr/local/etc/php/conf.d/tarazy.ini
WORKDIR /app

# Development: source is bind-mounted, the user matches the host UID so files stay owned by the developer.
FROM base AS dev
ARG UID=1000
ARG GID=1000
RUN groupadd -g "${GID}" app 2>/dev/null || true; useradd -m -u "${UID}" -g "${GID}" app 2>/dev/null || true
USER ${UID}:${GID}

# Coverage only (make coverage, CI php job): Xdebug in coverage mode. 3.6.0alpha1 is the first Xdebug that builds on
# PHP 8.6 (3.5.3 refuses >= 8.6, pcov 1.0.12 does not compile); never part of the web or worker images (ADR-0011).
FROM dev AS coverage
ARG XDEBUG_VERSION=3.6.0alpha1
ARG XDEBUG_SHA256=e4f1ad4de249cb1f64173bbace2ae6d5974537053830a6b16e0f1f19c6fa2f3c
ARG UID=1000
ARG GID=1000
USER root
RUN set -eux; \
    curl -fsSL -o /tmp/xdebug.tar.gz "https://github.com/xdebug/xdebug/archive/refs/tags/${XDEBUG_VERSION}.tar.gz"; \
    echo "${XDEBUG_SHA256}  /tmp/xdebug.tar.gz" | sha256sum -c -; \
    docker-php-source extract; \
    mkdir -p /usr/src/php/ext/xdebug; \
    tar xzf /tmp/xdebug.tar.gz -C /usr/src/php/ext/xdebug --strip-components=1; \
    docker-php-ext-install -j"$(nproc)" xdebug; \
    docker-php-source delete; \
    rm -f /tmp/xdebug.tar.gz; \
    echo 'xdebug.mode=coverage' > /usr/local/etc/php/conf.d/zz-coverage.ini
USER ${UID}:${GID}
