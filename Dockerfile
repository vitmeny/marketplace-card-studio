FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j "$(nproc)" gd \
    && rm -rf /var/lib/apt/lists/*

RUN printf 'memory_limit=384M\n' > "$PHP_INI_DIR/conf.d/studio-memory.ini"
