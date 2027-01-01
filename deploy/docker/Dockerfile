# ==========================================================================
# Imagens do Carimbo (homologacao em Docker). Ver docs/manual-docker-homologacao.md
#   app = PHP 8.3 (site, worker e scripts do banco)
#   web = nginx com a pasta public/
# ==========================================================================
FROM php:8.3-fpm-trixie AS base

# openssl: abre certificados .pfx antigos. postgresql-client: deploy/aplicar_banco.sh.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        openssl postgresql-client unzip \
        libfreetype-dev libicu-dev libjpeg62-turbo-dev libpng-dev libpq-dev libxml2-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" bcmath gd intl opcache pcntl pdo_pgsql pgsql soap zip; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /app

FROM base AS bibliotecas
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress
COPY src ./src
RUN COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize

FROM base AS app
COPY deploy/docker/php/carimbo.ini /usr/local/etc/php/conf.d/zz-carimbo.ini
COPY deploy/docker/php/pools.conf /usr/local/etc/php-fpm.d/zz-carimbo.conf
COPY . .
COPY --from=bibliotecas /app/vendor ./vendor
# O codigo fica so leitura; o sistema grava apenas em storage/.
RUN mkdir -p storage/certs storage/logs storage/pdf storage/tmp storage/xml \
    && chown -R www-data:www-data storage
USER www-data

FROM nginx:1.28-alpine AS web
COPY deploy/docker/nginx/web.conf /etc/nginx/conf.d/default.conf
COPY public /app/public
