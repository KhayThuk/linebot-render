FROM php:8.2-apache

# qrencode (libqrencode) generates a PNG image from our PromptPay payload.
# No Composer or bank API is required.
RUN apt-get update \
    && apt-get install -y --no-install-recommends qrencode \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite

# Do not expose existing cart/slip JSON files or debug logs over HTTP.
RUN printf '%s\n' \
    '<LocationMatch "^/(?:data(?:/|$)|debug\.log$)">' \
    '    Require all denied' \
    '</LocationMatch>' \
    > /etc/apache2/conf-available/linebot-private.conf \
    && a2enconf linebot-private

COPY . /var/www/html/
# Explicitly copy the tracker files so a Docker cache cannot omit newly added files.
COPY customers.php /var/www/html/customers.php
COPY khaythuk_tracking.php /var/www/html/khaythuk_tracking.php
COPY schema.sql /var/www/html/schema.sql
RUN chown -R www-data:www-data /var/www/html

CMD ["apache2-foreground"]
