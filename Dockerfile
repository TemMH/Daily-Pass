FROM composer:2 AS dependencies
WORKDIR /build
COPY service/composer.json service/composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --ignore-platform-req=ext-pdo_mysql

FROM php:8.3-apache AS bootstrap
COPY infra/secrets.php /infra/secrets.php

FROM php:8.3-apache AS web
RUN docker-php-ext-install pdo_mysql \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '<Directory /var/www/html>\nFallbackResource /index.php\n</Directory>\n' > /etc/apache2/conf-available/front-controller.conf \
    && a2enconf front-controller
WORKDIR /var/www
COPY infra/database.php infra/carrier.php /infra/

FROM web AS service
COPY --from=dependencies /build/vendor vendor
COPY service/ ./
COPY platform-mock/migrations /mock-migrations
COPY infra/provision.php /infra/provision.php
RUN mkdir -p migrations runtime && chown www-data:www-data runtime

FROM web AS platform-mock
COPY platform-mock/ ./

FROM composer:2 AS test-dependencies
WORKDIR /build
COPY tests/composer.json tests/composer.lock ./
RUN composer install --no-interaction --prefer-dist

FROM php:8.3-apache AS tests
WORKDIR /tests
COPY --from=test-dependencies /build/vendor vendor
COPY tests/ ./
CMD ["sh", "-ec", "php foundation.php && php vendor/bin/phpunit --do-not-cache-result Feature"]
