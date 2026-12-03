FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpng-dev libjpeg-dev libwebp-dev \
    && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd exif
RUN a2enmod rewrite headers
# Apache runs as the host user (compose.yaml sets APACHE_RUN_USER/GROUP to #UID/#GID), who owns data/ after
# `cms init` in the dev container. The uid must exist in the image: without a passwd entry Apache's children
# fail getpwuid (AH02155) and keep running as root.
ARG UID=1000
ARG GID=1000
RUN groupadd -o -g "$GID" chatcms && useradd -o -u "$UID" -g "$GID" -M -d /var/www -s /usr/sbin/nologin chatcms
ENV APACHE_DOCUMENT_ROOT=/var/www/site/public_html
RUN sed -ri "s#/var/www/html#\${APACHE_DOCUMENT_ROOT}#g" /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && printf 'ServerName localhost\n<Directory ${APACHE_DOCUMENT_ROOT}>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/chatcms.conf \
    && a2enconf chatcms
