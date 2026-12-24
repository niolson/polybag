# Stage 1: Install Composer dependencies
# Pin digests to prevent supply chain attacks — update with `docker manifest inspect <image>`
FROM php:8.4.28-cli-alpine@sha256:d64c04fbee7a93c48226fe40380b5e121856d90739dadb7c74574f9995338700 AS vendor

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --ignore-platform-reqs

# Stage 2: Build frontend assets
FROM node:22-alpine@sha256:83d923b3c7447fd998cbada9d918d67f64efc7375a104f4ce681f0e8cd496400 AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
COPY --from=vendor /app/vendor vendor

RUN npm run build

# Stage 3: PHP application
FROM php:8.4.28-fpm@sha256:89598ce2b089ebe8dd3772f7188a2d47300145fbcea6578de2db96c8e8f026bb AS app

# Changing this on every build forces apt-get to re-fetch the package index
# instead of reusing a stale cached layer, so OS security patches (e.g. Debian
# security-tracker fixes published after the last build) actually land.
ARG APT_CACHE_BUST=1

# PIE installs PHP extensions from Packagist and GitHub; PECL is deprecated.
# Pinned to a release with a hardcoded checksum — update both together from
# the `digest` of pie.phar on https://github.com/php/pie/releases
ARG PIE_VERSION=1.5.2
ARG PIE_SHA256=fe70c59738cf56ec00a818cf9cb9593da171aac86f5f1f859995b8839dfd2cc7
RUN set -eux; \
    curl -fsSL -o /usr/local/bin/pie \
        "https://github.com/php/pie/releases/download/${PIE_VERSION}/pie.phar"; \
    echo "${PIE_SHA256}  /usr/local/bin/pie" > /tmp/pie.sha256; \
    sha256sum -c /tmp/pie.sha256; \
    rm /tmp/pie.sha256; \
    chmod +x /usr/local/bin/pie

# Install system dependencies
RUN apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends \
    curl \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libwebp-dev \
    libicu-dev \
    libonig-dev \
    libpq-dev \
    libkrb5-3 \
    unixodbc \
    unixodbc-dev \
    odbcinst \
    openssh-client \
    unzip \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install \
        pdo_mysql \
        pdo_pgsql \
        zip \
        gd \
        intl \
        bcmath \
        opcache \
        pcntl \
        sockets \
    && pie install phpredis/phpredis:6.3.0 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Microsoft ODBC Driver 18 + pdo_sqlsrv, so DataSource records can import from a
# customer's SQL Server ERP. Installed from a version-pinned .deb with a
# hardcoded checksum rather than by adding Microsoft's apt repo, so a rebuild
# cannot silently pull a different driver. Update both the version and the
# checksum together from
# https://packages.microsoft.com/debian/13/prod/dists/trixie/main/binary-<arch>/Packages
# arm64 trails amd64 by a patch release, hence the separate pins.
ARG TARGETARCH
RUN set -eux; \
    arch="${TARGETARCH:-amd64}"; \
    case "$arch" in \
        amd64) msodbc_version=18.6.2.1-1; msodbc_sha256=11e26f96feb95a7ecf55544441fa24233fab0debe8901e0ca9715c19fea05ab0 ;; \
        arm64) msodbc_version=18.6.1.1-1; msodbc_sha256=7ff666b1d18387d1b5640093a4f42c1f0461d8715c9da31e2c03bb213d61743b ;; \
        *) echo "msodbcsql18: unsupported architecture '$arch'" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/msodbcsql18.deb \
        "https://packages.microsoft.com/debian/13/prod/pool/main/m/msodbcsql18/msodbcsql18_${msodbc_version}_${arch}.deb"; \
    echo "${msodbc_sha256}  /tmp/msodbcsql18.deb" > /tmp/msodbcsql18.sha256; \
    sha256sum -c /tmp/msodbcsql18.sha256; \
    ACCEPT_EULA=Y DEBIAN_FRONTEND=noninteractive dpkg -i /tmp/msodbcsql18.deb; \
    rm /tmp/msodbcsql18.deb /tmp/msodbcsql18.sha256; \
    pie install microsoft/pdo_sqlsrv:5.13.3; \
    rm /usr/local/bin/pie

WORKDIR /var/www/html

# Ensure PHP-FPM listens on all interfaces (not just localhost)
RUN printf '[global]\ndaemonize = no\n\n[www]\nlisten = 0.0.0.0:9000\n' > /usr/local/etc/php-fpm.d/zz-docker.conf

# Keep function arguments out of exception stack traces — they would carry
# recipient PII (addresses, phones) into logs and error tracking, which
# Amazon's data protection policy forbids. Enable OPcache for PHP-FPM; the
# image is immutable in production so timestamp validation is turned off.
RUN printf '%s\n' \
    'zend.exception_ignore_args = 1' \
    'opcache.enable = 1' \
    'opcache.memory_consumption = 192' \
    'opcache.interned_strings_buffer = 16' \
    'opcache.max_accelerated_files = 20000' \
    'opcache.validate_timestamps = 0' \
    > /usr/local/etc/php/conf.d/zz-polybag.ini

# Copy application source
COPY . .

# Remove hot file if it was copied from host (forces production manifest)
# Ensure bind-mount destinations exist as empty files. Use rm -rf before touch
# so that if Docker previously created a directory at these paths (due to a
# missing bind-mount source), the build doesn't silently embed that directory.
RUN rm -f public/hot \
    && rm -rf public/qz-certificate.pem && touch public/qz-certificate.pem \
    && rm -rf storage/app/private/qz-private-key.pem && touch storage/app/private/qz-private-key.pem

# Copy vendor from stage 1 and built assets from stage 2
COPY --from=vendor /app/vendor vendor
COPY --from=assets /app/public/build public/build

# Install Composer for autoload optimization
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
RUN composer dump-autoload --optimize

# Set permissions — o+rX normalizes source files regardless of host umask
RUN chmod -R o+rX . \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Pre-cache views only (config and routes are cached at runtime via
# entrypoint so they pick up .env values and produce consistent hashes)
RUN php artisan view:cache

# Copy entrypoint and the php-fpm pool sizing it writes at startup
COPY docker/entrypoint.sh docker/php-fpm-pool.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/php-fpm-pool.sh

EXPOSE 9000

ENTRYPOINT ["entrypoint.sh"]

# Stage 4: Nginx with built assets
FROM nginx:alpine@sha256:25a0ee122bb000ec1286aa01f6dd34c8e01fb1a2c730e723398c513093cdc2c8 AS nginx

# Same daily cache-bust as the app stage. Without it this stage is the pinned
# digest plus two COPYs, so Alpine security fixes published after the pin
# never land until the digest moves. ARGs are scoped to their stage, so it is
# declared again here.
ARG APT_CACHE_BUST=1
RUN apk upgrade --no-cache

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
