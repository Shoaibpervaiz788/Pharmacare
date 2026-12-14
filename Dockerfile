FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql && a2enmod rewrite

ENV SESSION_DRIVER=database

WORKDIR /var/www/html
COPY . /var/www/html

EXPOSE 80
CMD ["apache2-foreground"]
