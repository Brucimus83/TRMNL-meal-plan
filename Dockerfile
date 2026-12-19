FROM php:8.3-apache

# pdo_sqlite ships with the official image; enable rewrite so every path hits index.php
RUN a2enmod rewrite \
 && sed -ri 's!/var/www/html!/var/www/app/public!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
 && printf '<Directory /var/www/app/public>\n  AllowOverride None\n  FallbackResource /index.php\n</Directory>\n' > /etc/apache2/conf-enabled/mealplan.conf \
 && printf 'ServerTokens Prod\nAddType application/manifest+json .webmanifest\n' >> /etc/apache2/conf-enabled/mealplan.conf \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY app /var/www/app
RUN mkdir -p /data && chown -R www-data:www-data /data

ENV DATA_DIR=/data \
    TZ=Europe/London

VOLUME ["/data"]
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s CMD php -r 'exit(@file_get_contents("http://localhost/health") ? 0 : 1);'

CMD ["/var/www/app/bin/start.sh"]
