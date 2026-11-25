FROM php:8.4-fpm-alpine

# Install system dependencies
RUN apk add --no-cache \
    git \
    unzip \
    libzip-dev \
    postgresql-dev \
    supervisor && \
    docker-php-ext-install pdo pdo_pgsql zip

# Compile and enable Redis extension
RUN apk add --no-cache $PHPIZE_DEPS && pecl install redis && docker-php-ext-enable redis

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www

# Copy project files
COPY . .

# Install PHP dependencies (no dev deps for production)
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Set proper permissions
RUN chown -R www-data:www-data /var/www

# Expose the application port
EXPOSE 8000

# Default command: run migrations, seed demo data and start the built‑in server
CMD php artisan migrate --force && \
    php artisan db:seed --class=DummyDataSeeder && \
    php artisan serve --host=0.0.0.0 --port=8000
