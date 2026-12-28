# Production image for Fly.io: Nginx and PHP-FPM in one container, running as www-data on port 8080.
# Local development keeps using ../docker/backend.Dockerfile through Docker Compose.
# Configuration and secrets come from the runtime environment (fly.toml and Fly secrets), never from the image.

FROM composer:2 AS composer

FROM php:8.4-fpm-trixie AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq5 libpq-dev nginx \
    && docker-php-ext-install pdo_pgsql opcache \
    && apt-get purge -y libpq-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/conf.d \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm /usr/local/etc/php-fpm.d/*

FROM base AS vendor

RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader \
    && composer check-platform-reqs --no-dev

# Only the files the application needs at runtime. Tests, CI files, and local settings stay out of the image.
COPY artisan ./
COPY app app
COPY bootstrap bootstrap
COPY config config
COPY database database
COPY public public
COPY routes routes
RUN mkdir -p bootstrap/cache storage/app/private storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize --no-interaction

FROM base AS runtime

COPY <<'INI' /usr/local/etc/php/conf.d/zz-production.ini
expose_php = Off
memory_limit = 128M
max_execution_time = 30
post_max_size = 8M
upload_max_filesize = 2M
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 64
opcache.interned_strings_buffer = 8
opcache.max_accelerated_files = 10000
opcache.validate_timestamps = 0
realpath_cache_size = 4096K
realpath_cache_ttl = 600
INI

# One pool sized for 512 MB: up to 6 workers, started on demand and stopped when idle.
COPY <<'CONF' /usr/local/etc/php-fpm.d/www.conf
[global]
error_log = /proc/self/fd/2
log_limit = 8192
daemonize = no

[www]
listen = 127.0.0.1:9000
pm = ondemand
pm.max_children = 6
pm.process_idle_timeout = 30s
pm.max_requests = 500
ping.path = /fpm-ping
ping.response = pong
access.log = /dev/null
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
CONF

COPY <<'CONF' /etc/nginx/nginx.conf
worker_processes 1;
pid /tmp/nginx.pid;
error_log /dev/stderr warn;

events {
    worker_connections 256;
}

http {
    include /etc/nginx/mime.types;
    default_type application/octet-stream;
    access_log off;
    server_tokens off;
    sendfile on;
    keepalive_timeout 65;
    client_max_body_size 8m;

    client_body_temp_path /tmp/nginx/client_body;
    fastcgi_temp_path /tmp/nginx/fastcgi;
    proxy_temp_path /tmp/nginx/proxy;
    uwsgi_temp_path /tmp/nginx/uwsgi;
    scgi_temp_path /tmp/nginx/scgi;

    server {
        listen 8080 default_server;
        root /app/public;
        index index.php;

        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "DENY" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Strict-Transport-Security "max-age=31536000" always;

        # Fly health check: Nginx and PHP-FPM respond without touching PostgreSQL.
        location = /fpm-ping {
            include fastcgi_params;
            fastcgi_param SCRIPT_NAME /fpm-ping;
            fastcgi_param SCRIPT_FILENAME /fpm-ping;
            fastcgi_pass 127.0.0.1:9000;
        }

        location / {
            try_files $uri /index.php?$query_string;
        }

        location = /index.php {
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
            fastcgi_param DOCUMENT_ROOT $realpath_root;
            fastcgi_pass 127.0.0.1:9000;
        }

        # Only the front controller runs PHP. Other .php files and dotfiles are never served.
        location ~ \.php$ { return 404; }
        location ~ /\. { deny all; }
    }
}
CONF

# Starts PHP-FPM, then Nginx once PHP-FPM accepts connections. Stops both gracefully on SIGTERM, and exits if either one
# fails to start or dies so Fly restarts the machine.
COPY --chmod=755 <<'SH' /usr/local/bin/start-server
#!/bin/bash
set -euo pipefail

# During startup a stop signal ends what already runs. It sends SIGTERM because a background job ignores SIGQUIT until
# it installs its own handler.
trap 'kill -TERM $(jobs -p) 2>/dev/null || true; wait; exit 0' TERM INT

mkdir -p /tmp/nginx
# The app has no views of its own, so only configuration, routes, and events are cached.
php /app/artisan config:cache --no-interaction
php /app/artisan route:cache --no-interaction
php /app/artisan event:cache --no-interaction

php-fpm &
fpm=$!

# Nginx must not listen before PHP-FPM does, or a request during a cold start is answered with 502. The wait ends when
# PHP-FPM dies, or after 100 attempts (about 10 seconds).
attempts=100
until (: > /dev/tcp/127.0.0.1/9000) 2>/dev/null; do
    if ! kill -0 "$fpm" 2>/dev/null || ((--attempts == 0)); then
        echo 'PHP-FPM did not start.' >&2
        kill -TERM "$fpm" 2>/dev/null || true
        exit 1
    fi
    sleep 0.1
done

nginx -e stderr -g 'daemon off;' &
web=$!

trap 'kill -QUIT "$web" "$fpm" 2>/dev/null; wait; exit 0' TERM INT
wait -n || true
kill -TERM "$web" "$fpm" 2>/dev/null || true
exit 1
SH

WORKDIR /app
COPY --from=vendor --chown=root:root /app /app
RUN chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 8080
STOPSIGNAL SIGTERM
CMD ["start-server"]
