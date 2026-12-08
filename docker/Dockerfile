FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libevent-dev \
        libssl-dev \
        pkg-config \
        git \
        unzip \
    && docker-php-ext-install -j$(nproc) sockets pcntl posix opcache \
    && printf "\n\n\n\n\n\n\n\n\n" | pecl install event \
    && echo "extension=event.so" > /usr/local/etc/php/conf.d/zz-event.ini \
    && printf "opcache.enable=1\nopcache.enable_cli=1\nopcache.jit=tracing\nopcache.jit_buffer_size=64M\n" > /usr/local/etc/php/conf.d/zz-jit.ini \
    && php -m | grep -i "^event$" \
    && php -m | grep -i "^sockets$" \
    && php -m | grep -i "^Zend OPcache$" \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json /app/composer.json
RUN composer install --no-dev --no-interaction --no-scripts --optimize-autoloader

COPY src /app/src
COPY docker/server.php /app/docker/server.php
RUN composer dump-autoload --no-dev --optimize --no-interaction

EXPOSE 9000/udp

CMD ["php", "/app/docker/server.php", "start"]
