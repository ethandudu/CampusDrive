FROM php:8.5-apache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Ajout des librairies pour l'extension GD (nécessaire pour les Captchas)
RUN apt-get update && apt-get install -y \
    libzip-dev zip unzip \
    libpng-dev libjpeg-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_mysql zip gd

# headers: the security headers of app/.htaccess
RUN a2enmod rewrite headers

RUN echo "file_uploads = On\n" \
         "memory_limit = 256M\n" \
         "upload_max_filesize = 10M\n" \
         "post_max_size = 10M\n" \
         "max_execution_time = 300\n" \
         > /usr/local/etc/php/conf.d/uploads.ini

# Never show PHP errors to visitors: they go to the container logs, without the arguments of the calls
# (passwords, tokens). error_log is left unset on purpose: Apache and the CLI then both write to stderr.
RUN printf '%s\n' \
         "display_errors = Off" \
         "display_startup_errors = Off" \
         "log_errors = On" \
         "error_reporting = E_ALL" \
         "expose_php = Off" \
         "zend.exception_ignore_args = On" \
         > /usr/local/etc/php/conf.d/errors.ini

RUN chown -R www-data:www-data /var/www/html

# Uploaded files live outside the web root and are only served through view.php.
RUN mkdir -p /var/www/uploads && chown www-data:www-data /var/www/uploads && chmod 750 /var/www/uploads

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]