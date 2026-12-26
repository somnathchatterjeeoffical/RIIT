FROM php:8.3-apache

# Install system dependencies & PHP extensions required by RIIT CMS (SQLite, cURL for Razorpay, mbstring, zip, opcache)
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libsqlite3-dev \
        libcurl4-openssl-dev \
        libonig-dev \
        libzip-dev \
        curl \
    && docker-php-ext-install -j$(nproc) \
        pdo_sqlite \
        curl \
        mbstring \
        zip \
        opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Recommended PHP production defaults
RUN { \
    echo "expose_php = Off"; \
    echo "display_errors = Off"; \
    echo "log_errors = On"; \
    echo "error_log = /proc/self/fd/2"; \
    echo "upload_max_filesize = 10M"; \
    echo "post_max_size = 12M"; \
    echo "memory_limit = 256M"; \
    echo "max_execution_time = 60"; \
    echo "session.cookie_httponly = 1"; \
    echo "session.cookie_samesite = Lax"; \
    echo "date.timezone = Asia/Kolkata"; \
    echo "opcache.enable = 1"; \
    echo "opcache.memory_consumption = 128"; \
    echo "opcache.validate_timestamps = 0"; \
} > /usr/local/etc/php/conf.d/riit-cms.ini

WORKDIR /var/www/html
COPY . /var/www/html

# Preserve clean Apache security rules & deny direct web access to private dirs/secrets
RUN { \
    echo '<Directory /var/www/html>'; \
    echo '  AllowOverride All'; \
    echo '  Options -Indexes +FollowSymLinks'; \
    echo '  Require all granted'; \
    echo '</Directory>'; \
    echo '<DirectoryMatch "^/var/www/html/(config|includes|data|uploads|\.git)">'; \
    echo '  Require all denied'; \
    echo '</DirectoryMatch>'; \
    echo '<FilesMatch "^(\.env|\.env\..*|.*\.sqlite|.*\.sqlite-wal|.*\.sqlite-shm|Dockerfile|render\.yaml)$">'; \
    echo '  Require all denied'; \
    echo '</FilesMatch>'; \
} > /etc/apache2/conf-available/riit-security.conf \
    && a2enconf riit-security

# Create dynamic entrypoint that binds Render's $PORT and initializes persistent disk (/var/data)
RUN printf '%s\n' \
    '#!/bin/sh' \
    'set -e' \
    'PORT="${PORT:-10000}"' \
    'sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf' \
    'sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf' \
    'DATA_DIR="${RIIT_DATA_DIR:-/var/www/html/data}"' \
    'UPLOAD_DIR="${RIIT_UPLOAD_DIR:-/var/www/html/uploads}"' \
    'mkdir -p "${DATA_DIR}" "${DATA_DIR}/backups" "${UPLOAD_DIR}/photos" "${UPLOAD_DIR}/docs" "${UPLOAD_DIR}/college"' \
    'if [ ! -f "${DATA_DIR}/riit_cms.sqlite" ] && [ -f /var/www/html/data/riit_cms.sqlite ]; then' \
    '  cp /var/www/html/data/riit_cms.sqlite "${DATA_DIR}/riit_cms.sqlite"' \
    'fi' \
    'chown -R www-data:www-data "${DATA_DIR}" "${UPLOAD_DIR}"' \
    'chmod -R 755 "${DATA_DIR}" "${UPLOAD_DIR}"' \
    'exec apache2-foreground' \
    > /usr/local/bin/render-start.sh \
    && chmod +x /usr/local/bin/render-start.sh

EXPOSE 10000
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT:-10000}/health.php" || exit 1

CMD ["/usr/local/bin/render-start.sh"]
