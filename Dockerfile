FROM php:8.3-apache

# Aplikasi memakai PDO MySQL; tidak membutuhkan ekstensi PHP tambahan.
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite

# Gunakan Composer hanya untuk memasang dependensi aplikasi.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Cache layer dependensi agar build berikutnya lebih cepat.
COPY composer.json composer.lock* ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --classmap-authoritative

COPY . .

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

CMD ["apache2-foreground"]
