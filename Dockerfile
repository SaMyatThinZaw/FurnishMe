FROM php:8.5.13-apache-trixie@sha256:256c25149bca6639f538ece3c5dda90684409227dec546b87ca174950569b8f1

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6 libjpeg62-turbo libpng16-16t64 libwebp7 \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j2 gd pdo_mysql \
    && apt-get purge -y --auto-remove libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/furnishme
COPY app/ app/
COPY components/ components/
COPY config/ config/
COPY database/ database/
COPY deployment/ deployment/
COPY public/ public/
COPY scripts/ scripts/

COPY deployment/docker/config.php config/config.local.php
COPY deployment/docker/furnishme.ini /usr/local/etc/php/conf.d/furnishme.ini
COPY deployment/docker/apache.conf /etc/apache2/sites-available/furnishme.conf
COPY --chmod=0755 deployment/docker/start-php.sh /usr/local/bin/furnishme-start

RUN install -d -m 0750 -o root -g www-data storage storage/logs \
    && install -d -m 0700 -o www-data -g www-data storage/security storage/sessions storage/tmp \
    && install -m 0600 -o www-data -g www-data /dev/null storage/logs/php-error.log \
    && install -d -m 0755 public/uploads \
    && install -d -m 0750 -o www-data -g www-data public/uploads/products \
    && a2dissite 000-default \
    && a2disconf serve-cgi-bin \
    && a2dismod -f autoindex \
    && a2ensite furnishme \
    && apache2ctl -t

ENTRYPOINT ["furnishme-start"]
CMD ["apache2-foreground"]
