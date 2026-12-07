FROM php:8.4.28-fpm-alpine
WORKDIR /opt/laravel
EXPOSE 80

# Install additional packages
RUN apk --no-cache add supervisor nginx mariadb-client icu-dev icu-libs libzip-dev autoconf gcc g++ make \
    && docker-php-ext-install pdo pdo_mysql intl zip \
    && pecl install opentelemetry \
    && docker-php-ext-enable opentelemetry

# Declare image volumes
VOLUME /opt/laravel/storage

# Define a health check
HEALTHCHECK --interval=30s --timeout=15s --start-period=15s --retries=5 CMD curl -f http://localhost/public/up || exit 1

# Copy conf.d files
COPY conf.d/supervisor/supervisord.conf /etc/supervisord.conf
COPY conf.d/php-fpm/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf
COPY conf.d/php/php.ini /usr/local/etc/php/conf.d/php.ini
COPY conf.d/nginx/default.conf /etc/nginx/nginx.conf
# docker-php-ext-enable opcache sodium
# COPY conf.d/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Scheduler setup
# @TODO: nikola - https://dev.to/spiechu/how-to-run-laravel-scheduler-in-docker-container-d1p
RUN touch /var/log/cron.log
RUN echo "* * * * * /usr/local/bin/php /opt/laravel/artisan schedule:run >> /var/log/cron.log 2>&1" | crontab -

# Add the entrypoint
ADD entrypoint.sh /root/entrypoint.sh
RUN chmod +x /root/entrypoint.sh
ENTRYPOINT ["/root/entrypoint.sh"]

# Fetch composer from its docker image, and run it
COPY --from=composer/composer:latest-bin /composer /usr/bin/composer
COPY composer.json composer.lock ./
# no --no-dev, we need dev to run tests
# TODO: or mirror frontend container: volumify vendor, install on the fly
RUN composer install --no-interaction --no-scripts --optimize-autoloader --no-dev
ARG DOCKER_TAG
ENV APP_VERSION=$DOCKER_TAG

# Copy everything (respects .dockerignore)
COPY . .
# Reown by www-data and make sure setgid bit is on for storage, so
#   any new folders created in ./storage will inherit the group www-data
RUN chown -R www-data:www-data ./ \
    && mkdir -p storage/app/private storage/app/public \
      storage/framework/cache storage/framework/sessions \
      storage/framework/testing storage/framework/views \
    && chmod -R u=rwx,g=rws,o=rx ./storage
