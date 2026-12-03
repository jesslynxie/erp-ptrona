FROM php:8.2-apache

run apt-get update && apt-get install -y libonig-dev \
    && docker-php-ext-install pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

# api.php expects api_accounting.php one directory above the web root.
COPY RonaKopi_CRM_API_Patch/api_accounting.php /var/www/api_accounting.php

# Main PHP/HTML application
COPY RonaKopi_CRM_API_Patch/rona_kopi_patch/ /var/www/html/
COPY db.php /var/www/html/db.php 
# PHP upload/config settings needed by the KYC upload feature
COPY php.ini /usr/local/etc/php/conf.d/rona-kopi.ini

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

CMD ["apache2-foreground"]
