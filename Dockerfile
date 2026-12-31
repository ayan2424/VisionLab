FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN --mount=type=secret,id=build_ca,target=/etc/ssl/certs/ca-certificates.crt NODE_EXTRA_CA_CERTS=/etc/ssl/certs/ca-certificates.crt npm ci
COPY vite.config.js tailwind.config.js postcss.config.js tsconfig.json ./
COPY resources/ resources/
RUN npm run typecheck && npm run build

FROM php:8.4-fpm-alpine AS runtime
RUN --mount=type=secret,id=build_ca,target=/etc/ssl/certs/ca-certificates.crt apk add --no-cache docker-cli bash unzip libpng libjpeg-turbo freetype libzip oniguruma icu-libs \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libpng-dev libjpeg-turbo-dev freetype-dev libzip-dev oniguruma-dev icu-dev linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 pdo_mysql mbstring gd zip exif pcntl bcmath intl opcache sockets \
    && apk del .build-deps \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /var/www/html
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-visionlab.conf

FROM runtime AS dependencies
COPY --from=composer:2.8.8 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN --mount=type=secret,id=build_ca,target=/etc/ssl/certs/ca-certificates.crt composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN mkdir -p bootstrap/cache storage/app/private/extensions storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --optimize --no-dev \
    && composer check-platform-reqs --no-dev

FROM nginx:alpine AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY public/ /var/www/html/public/
COPY --from=assets /app/public/build /var/www/html/public/build
RUN chmod -R a+rX /var/www/html/public

FROM runtime AS backend
COPY --from=dependencies /var/www/html ./
COPY --from=assets /app/public/build ./public/build
RUN chmod -R a+rX . && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 9000
CMD ["php-fpm"]
