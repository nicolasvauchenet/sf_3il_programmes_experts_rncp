FROM dunglas/frankenphp:1-php8.4-bookworm

RUN apt update && apt install -y \
    git \
    unzip \
    acl \
    libzip-dev \
    libsqlite3-dev \
    && docker-php-ext-install pdo_sqlite zip \
    && rm -rf /var/lib/apt/lists/*

# Documents de promotion : 20 Mo par fichier (voir PromotionDocumentType). PHP limite sinon à 2 Mo.
RUN printf 'upload_max_filesize = 20M\npost_max_size = 25M\n' > "$PHP_INI_DIR/conf.d/uploads.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY . /app

RUN mkdir -p /app/data /app/var/cache /app/var/log

ENV APP_ENV=prod
ENV COMPOSER_ALLOW_SUPERUSER=1

RUN composer install \
    --no-dev \
    --optimize-autoloader \
    --no-interaction

RUN php bin/console asset-map:compile \
 && php bin/console cache:clear --env=prod \
 && php bin/console cache:warmup --env=prod

COPY docker/Caddyfile /etc/caddy/Caddyfile

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
