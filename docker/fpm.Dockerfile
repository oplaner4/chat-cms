# Apache (mpm_event) handing PHP to PHP-FPM over proxy_fcgi, as on most shared hosting; one image, two processes.
# Used by scripts/test-http to verify the .htaccess set; the mod_php counterpart is web.Dockerfile.
FROM php:8.3-fpm
RUN apt-get update && apt-get install -y --no-install-recommends apache2 libpng-dev libjpeg-dev libwebp-dev \
    && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd exif
# Same UID handling as web.Dockerfile: Apache and the FPM workers run as the host user, who owns the site files.
ARG UID=1000
ARG GID=1000
RUN groupadd -o -g "$GID" chatcms && useradd -o -u "$UID" -g "$GID" -M -d /var/www -s /usr/sbin/nologin chatcms
# FPM on a unix socket shared with Apache; workers as chatcms; only .php files are ever executed.
RUN printf '[www]\nuser = chatcms\ngroup = chatcms\nlisten = /run/php-fpm.sock\nlisten.owner = chatcms\nlisten.group = chatcms\nlisten.mode = 0660\nsecurity.limit_extensions = .php\nclear_env = no\n' \
        > /usr/local/etc/php-fpm.d/zzz-chatcms.conf
RUN a2dismod -f mpm_prefork 2>/dev/null; a2enmod mpm_event proxy proxy_fcgi rewrite headers setenvif \
    && sed -ri 's/^export APACHE_RUN_(USER|GROUP)=.*/export APACHE_RUN_\1=chatcms/' /etc/apache2/envvars \
    && a2dissite 000-default
COPY docker/fpm-httpd.conf /etc/apache2/sites-available/chatcms.conf
RUN a2ensite chatcms
EXPOSE 80
CMD ["sh", "-c", "php-fpm -D && exec apachectl -D FOREGROUND"]
