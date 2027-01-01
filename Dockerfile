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
RUN chown -R www-data:www-data /var/www/html

CMD ["apache2-foreground"]
