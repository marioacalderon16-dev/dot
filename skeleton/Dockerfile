FROM dunglas/frankenphp:1-php8.5
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction && mkdir -p var
ENV FRANKENPHP_CONFIG="worker ./public/index.php" APP_DEBUG=0
