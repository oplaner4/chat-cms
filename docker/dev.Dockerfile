FROM php:8.3-cli
ARG TARGETARCH
RUN apt-get update && apt-get install -y --no-install-recommends git unzip curl rsync ca-certificates libzip-dev libpng-dev libjpeg-dev libwebp-dev \
    && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd zip exif
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY app/styles/tailwind.lock /tmp/tailwind.lock
RUN set -eu; \
    case "${TARGETARCH:-amd64}" in \
        amd64) arch=x64 ;; \
        arm64) arch=arm64 ;; \
        *) echo "unsupported architecture: ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    version="$(awk '$1 == "version" {print $2}' /tmp/tailwind.lock)"; \
    sum="$(awk -v k="linux-$arch" '$1 == "sha256" && $2 == k {print $3}' /tmp/tailwind.lock)"; \
    [ -n "$version" ]; [ -n "$sum" ]; \
    curl -fsSL -o /usr/local/bin/tailwindcss "https://github.com/tailwindlabs/tailwindcss/releases/download/v${version}/tailwindcss-linux-${arch}"; \
    echo "${sum}  /usr/local/bin/tailwindcss" | sha256sum -c -; \
    chmod 0755 /usr/local/bin/tailwindcss
WORKDIR /repo
