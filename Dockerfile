# API de EcoVolt en Docker (para Railway u otro hosting con Docker).
# La configuración va en variables de entorno (las mismas claves de .env.example); no se copia .env.
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'expose_php = Off\npost_max_size = 8M\nupload_max_filesize = 8M\n' > "$PHP_INI_DIR/conf.d/ecovolt.ini" \
 && sed -ri 's!DocumentRoot /var/www/html$!DocumentRoot /var/www/html/public!' /etc/apache2/sites-available/000-default.conf

COPY docker/apache.conf /etc/apache2/conf-enabled/ecovolt.conf
COPY . /var/www/html
RUN sed -i 's/\r$//' /var/www/html/docker/iniciar.sh \
 && chmod +x /var/www/html/docker/iniciar.sh \
 && chown -R www-data:www-data /var/www/html/storage

ENTRYPOINT ["/var/www/html/docker/iniciar.sh"]
CMD ["apache2-foreground"]
