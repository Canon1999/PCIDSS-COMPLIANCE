FROM richarvey/nginx-php-fpm:latest

WORKDIR /var/www/html

# Copy composer files first from pci-lite subdirectory
COPY pci-lite/composer.json pci-lite/composer.lock ./

# Install dependencies before copying the full application
RUN composer install --no-interaction --optimize-autoloader --no-dev

# Copy the rest of the Laravel application from pci-lite
COPY pci-lite/ .

# Image configuration
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV SKIP_COMPOSER=0
ENV WEBROOT=/var/www/html/public
ENV PHP_ERRORS_STDERR=1
ENV RUN_SCRIPTS=1
ENV APP_ENV=production
ENV APP_DEBUG=false
ENV LOG_CHANNEL=stderr

EXPOSE 80

CMD ["/start.sh"]
