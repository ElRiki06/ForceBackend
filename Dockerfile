# syntax=docker/dockerfile:1
FROM php:8.5.12-apache-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev unzip ca-certificates \
    && docker-php-ext-install -j2 pdo_pgsql pgsql bcmath mbstring \
    && apt-mark manual libpq5 libonig5 ca-certificates \
    && apt-get purge -y --auto-remove libpq-dev libonig-dev $PHPIZE_DEPS \
    && a2enmod rewrite headers setenvif \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
ENV PORT=10000 APACHE_DOCUMENT_ROOT=/var/www/html/public
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/force.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/force.ini

FROM runtime AS dependencies
COPY --from=composer:2.11.1 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-progress
COPY app/ app/
COPY bootstrap/ bootstrap/
COPY config/ config/
COPY public/ public/
COPY resources/ resources/
COPY routes/ routes/
COPY artisan ./artisan
COPY scripts/verify-runtime.php scripts/verify-runtime.php
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

FROM runtime AS production
COPY --from=dependencies --chown=www-data:www-data /var/www/html /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/force-entrypoint
RUN chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2 \
    && chmod 755 /usr/local/bin/force-entrypoint \
    && apt-get purge -y --auto-remove unzip
USER www-data
EXPOSE 10000
ENTRYPOINT ["sh", "/usr/local/bin/force-entrypoint"]
CMD ["apache2-foreground"]
