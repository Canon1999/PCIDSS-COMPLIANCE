FROM richarvey/nginx-php-fpm:latest

WORKDIR /var/www/html

# Allow composer to run as root inside the container
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV SKIP_COMPOSER=0
ENV WEBROOT=/var/www/html/public
ENV PHP_ERRORS_STDERR=1
ENV RUN_SCRIPTS=1
ENV APP_ENV=production
ENV APP_DEBUG=false
ENV LOG_CHANNEL=stderr

COPY . .

# Install PHP dependencies
RUN composer install --no-interaction --optimize-autoloader --no-dev \
    && mkdir -p database \
    && touch database/database.sqlite \
    && chown -R www-data:www-data storage bootstrap/cache database

# Expose port 80 for Render
EXPOSE 80

# Start the application
CMD ["/start.sh"]
