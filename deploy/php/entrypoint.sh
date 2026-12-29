#!/bin/sh
set -eu

LISTEN_PORT="${PORT:-8080}"

sed -ri "s/Listen [0-9]+/Listen ${LISTEN_PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${LISTEN_PORT}>/g" /etc/apache2/sites-available/000-default.conf

DATA_DIR="${QUIZITE_DATA_DIR:-/var/lib/quizite-data}"
mkdir -p "${DATA_DIR}"
chown -R www-data:www-data "${DATA_DIR}" 2>/dev/null || true

exec apache2-foreground
