FROM alpine:3.25

# Prebuilt PHP packages: nothing is compiled, so the image builds quickly.
RUN apk add --no-cache \
        php84 php84-bcmath php84-ctype php84-curl php84-dom php84-fileinfo php84-iconv \
        php84-mbstring php84-opcache php84-openssl php84-pcntl php84-pdo_pgsql php84-phar \
        php84-posix php84-session php84-simplexml php84-tokenizer php84-xml php84-xmlwriter php84-zip \
    && ln -sf /usr/bin/php84 /usr/bin/php

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader --no-progress

COPY . .
RUN cp .env.example .env \
    && composer dump-autoload --optimize \
    && php artisan key:generate

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
