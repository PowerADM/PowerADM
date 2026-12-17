# syntax=docker/dockerfile:1

FROM php:8.4-apache-bookworm AS runtime

RUN docker-php-ext-install -j"$(nproc)" opcache pdo_mysql \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Symfony Dotenv needs to see environment variables passed to Apache.
RUN echo 'variables_order = "EGPCS"' > "$PHP_INI_DIR/conf.d/poweradm.ini"

WORKDIR /var/www/html
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

FROM runtime AS build

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY .env importmap.php ./
COPY assets/ assets/
COPY bin/ bin/
COPY config/ config/
COPY migrations/ migrations/
COPY public/ public/
COPY src/ src/
COPY templates/ templates/
COPY translations/ translations/

RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
    && php bin/console assets:install public --no-interaction \
    && php bin/console importmap:install --no-interaction \
    && php bin/console asset-map:compile --no-interaction \
    && php bin/console cache:clear --no-interaction

FROM runtime

ENV APP_ENV=prod APP_DEBUG=0

COPY --from=build /var/www/html/ /var/www/html/
RUN chown -R www-data:www-data var
