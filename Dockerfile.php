FROM php:8.2-fpm

# Install dependencies needed for Postgres, GD, and Imagick
RUN apt-get update && apt-get install -y \
    libpq-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    libmagickwand-dev \
    imagemagick \
    $PHPIZE_DEPS \
    && docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
        --with-webp \
    && docker-php-ext-install \
        pdo \
        pdo_pgsql \
        gd \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Production PHP settings: errors to the log (not the page), no version header (docker/php-security.ini)
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php-security.ini /usr/local/etc/php/conf.d/zz-security.ini

# ImageMagick may only handle the four picture formats the site accepts (docker/imagemagick-policy.xml)
COPY docker/imagemagick-policy.xml /tmp/imagemagick-policy.xml
RUN for d in /etc/ImageMagick-6 /etc/ImageMagick-7; do \
        if [ -d "$d" ]; then cp /tmp/imagemagick-policy.xml "$d/policy.xml"; fi; \
    done && rm /tmp/imagemagick-policy.xml

WORKDIR /var/www/html

# Only the website itself (docker-compose.yml mounts ./src here as well). .dockerignore keeps out
# .env, .git and users' uploads.
COPY src/ /var/www/html/

# PHP-FPM natively communicates on port 9000
EXPOSE 9000
