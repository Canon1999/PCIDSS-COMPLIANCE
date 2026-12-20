#!/usr/bin/env bash

cd /var/www/html

echo "🚀 Starting Laravel application..."

if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "📦 Running database migrations..."
    php artisan migrate --force
fi

if [ "$RUN_SEED" = "true" ]; then
    echo "🌱 Loading initial PCI-Lite data..."
    php artisan db:seed --force
fi

echo "⚙️ Caching configuration..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "✅ Starting PHP-FPM..."
php-fpm -F
