FROM php:8.3-fpm-alpine
RUN apk add --no-cache libpq && \
    apk add --no-cache --virtual .build-deps postgresql-dev $PHPIZE_DEPS && \
    docker-php-ext-install pdo_pgsql && \
    apk del .build-deps
WORKDIR /var/www
COPY src/ /var/www/src/
COPY public/ /var/www/public/
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-fortiforge.ini
RUN chown -R www-data:www-data /var/www
USER www-data
