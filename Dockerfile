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
COPY infra/database.php /infra/database.php

FROM web AS service
COPY --from=dependencies /build/vendor vendor
COPY service/ ./
COPY infra/provision.php /infra/provision.php
RUN mkdir -p migrations runtime && chown www-data:www-data runtime

FROM web AS platform-mock
COPY platform-mock/ ./

FROM php:8.3-apache AS tests
COPY tests/ /tests/
CMD ["php", "/tests/foundation.php"]
