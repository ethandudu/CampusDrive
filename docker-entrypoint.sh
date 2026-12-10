#!/bin/sh
set -e

if [ "${SKIP_COMPOSER_INSTALL:-0}" = "1" ]; then
    # wait for the vendor directory to be created by another process
    waited=0
    while [ ! -f /var/www/html/vendor/autoload.php ] && [ "$waited" -lt 300 ]; do
        sleep 2
        waited=$((waited + 1))
    done
elif [ -f /var/www/html/composer.json ]; then
    composer install --no-interaction --no-progress --optimize-autoloader
fi

exec "$@"
