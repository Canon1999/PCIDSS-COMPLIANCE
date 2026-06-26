FROM richarvey/nginx-php-fpm:latest

WORKDIR /var/www/html

# Copy the Laravel application from the pci-lite subfolder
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

RUN composer install --no-interaction --optimize-autoloader --no-dev

EXPOSE 80

CMD ["/start.sh"]
