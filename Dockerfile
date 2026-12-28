FROM php:8.4.29-cli

RUN apt-get update && \
    apt-get upgrade -y && \
    apt-get install -y --no-install-recommends git unzip && \
    rm -rf /var/lib/apt/lists/*

RUN pecl install xdebug-3.5.3 && \
    docker-php-ext-enable xdebug && \
    echo 'xdebug.mode = coverage' > "$PHP_INI_DIR/conf.d/xdebug-mode.ini"

COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer

RUN echo 'phar.readonly = Off' > "$PHP_INI_DIR/conf.d/phar.ini"

WORKDIR /opt/sdk
