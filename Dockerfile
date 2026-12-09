FROM dunglas/frankenphp:1-php8.4-bookworm AS base

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && install-php-extensions bcmath exif gd intl pdo_mysql pdo_pgsql zip

WORKDIR /app

FROM base AS application
COPY . .

RUN tar -xzf vendor-local.tar.gz -C /app \
    && rm vendor-local.tar.gz \
    && tar -xzf site-public-media.tar.gz -C /app \
    && rm site-public-media.tar.gz \
    && mkdir -p storage/framework/cache/data storage/framework/sessions \
    storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data /app

FROM base AS runtime

COPY --from=application --chown=www-data:www-data /app /app
COPY --chown=www-data:www-data Caddyfile /etc/frankenphp/Caddyfile

RUN setcap -r /usr/local/bin/frankenphp \
    && chown -R www-data:www-data /config/caddy /data/caddy

ENV PORT=10000 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

USER www-data

CMD ["sh", "-c", "set -e; if [ -n \"${ADMIN_INITIAL_PASSWORD:-}\" ]; then php artisan admin:bootstrap; fi; exec frankenphp run --config /etc/frankenphp/Caddyfile"]
