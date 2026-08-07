FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git procps redis-tools unzip util-linux \
    && docker-php-ext-install pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1

RUN printf '%s\n' 'memory_limit=1G' > /usr/local/etc/php/conf.d/benchmark.ini

RUN composer create-project --no-interaction --prefer-dist laravel/laravel:^12.0 /benchmark-app

COPY . /package

RUN cd /benchmark-app \
    && composer config repositories.efficient-queues '{"type":"path","url":"/package","options":{"symlink":true}}' \
    && composer require --no-interaction --prefer-dist --with-all-dependencies \
        'facum/laravel-efficient-queues:*@dev' 'predis/predis:^2.3'

COPY benchmarks/fixture/app /benchmark-app/app
COPY benchmarks/fixture/bootstrap/providers.php /benchmark-app/bootstrap/providers.php

WORKDIR /benchmark-app

RUN php artisan package:discover --ansi

ENV APP_ENV=benchmark \
    APP_DEBUG=false \
    CACHE_STORE=array \
    EFFICIENT_QUEUES_DASHBOARD=false \
    EFFICIENT_QUEUES_TELEMETRY=false \
    LOG_CHANNEL=stderr \
    QUEUE_CONNECTION=redis \
    REDIS_CLIENT=predis \
    REDIS_HOST=redis
