# Production image. Build and run it through compose.yaml, see .env.prod.example.

# tailwind: app.css imports tailwindcss-neumorphism-ui from node_modules
FROM node:22-slim AS node
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci

FROM dunglas/frankenphp:1-php8.5
RUN install-php-extensions pdo_mysql intl opcache zip gd exif
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
# covers may be 5M (CollectionsFormType); sessions live on a volume so a redeploy keeps people logged in
RUN printf 'expose_php=0\nupload_max_filesize=6M\npost_max_size=8M\nsession.save_path=/app/var/share/sessions\n' > "$PHP_INI_DIR/conf.d/app.ini"

WORKDIR /app
# APP_SHARE_DIR (cache, rate limits, sessions: on a volume) is compiled in below, so it must be set here, not only when run
ENV APP_ENV=prod COMPOSER_ALLOW_SUPERUSER=1 APP_SHARE_DIR=var/share

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

COPY . .
COPY --from=node /app/node_modules ./node_modules

# dump-env --empty: there is no .env in the image, all settings come from real environment variables
RUN composer dump-autoload --no-dev --classmap-authoritative --strict-psr \
    && composer dump-env prod --empty \
    && composer check-platform-reqs --no-dev \
    && mkdir -p var/share/sessions public/uploads/covers \
    && APP_SECRET=build DEFAULT_URI=http://localhost DATABASE_URL=mysql://u:p@db/app?serverVersion=8.4.0 \
       sh -c 'php bin/console cache:clear && php bin/console assets:install public && php bin/console importmap:install && php bin/console tailwind:build --minify && php bin/console asset-map:compile' \
    && rm -rf node_modules var/tailwind
