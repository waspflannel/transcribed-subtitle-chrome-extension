FROM dunglas/frankenphp:php8.4-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends curl \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql intl mbstring zip pcntl redis

COPY php.ini /usr/local/etc/php/conf.d/99-transcribe.ini
COPY Caddyfile /etc/caddy/Caddyfile

RUN frankenphp validate --config /etc/caddy/Caddyfile --adapter caddyfile

WORKDIR /app

EXPOSE 8001

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]
