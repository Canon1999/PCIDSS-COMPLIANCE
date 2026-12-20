FROM richarvey/nginx-php-fpm:latest

WORKDIR /var/www/html

# Image configuration
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV SKIP_COMPOSER=0
ENV WEBROOT=/var/www/html/public
ENV PHP_ERRORS_STDERR=1
ENV RUN_SCRIPTS=1
ENV APP_ENV=production
ENV APP_DEBUG=false
ENV LOG_CHANNEL=stderr

COPY pci-lite/ .

# Install dependencies only after the Artisan application is present.
RUN composer install --no-interaction --optimize-autoloader --no-dev \
    && mkdir -p database \
    && touch database/database.sqlite \
    && chown -R www-data:www-data storage bootstrap/cache database

EXPOSE 80

CMD ["/start.sh"]
