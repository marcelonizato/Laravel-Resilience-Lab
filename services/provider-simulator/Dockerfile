FROM dunglas/frankenphp:1.13.4-php8.4-alpine

RUN install-php-extensions pdo_sqlite

COPY Caddyfile /etc/caddy/Caddyfile
COPY bootstrap.php /app/bootstrap.php
COPY src /app/src
COPY bin /app/bin
COPY public /app/public

ENV LEDGER_PATH=/data/ledger.sqlite
ENV SERVER_NAME=:80

RUN mkdir -p /data

VOLUME /data
EXPOSE 80
