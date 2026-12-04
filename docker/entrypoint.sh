#!/bin/sh
# HIMS container start-up. Runs on every deploy and every restart.
#
# Everything here is deliberately at runtime rather than at image build time:
# `docker build` on Render does not see the service's environment variables, so
# a config cache baked into the image would hold empty strings for every
# credential. Caching here bakes in what Render actually injected.
set -e

: "${PORT:=10000}"
export PORT

# Map common managed MariaDB/MySQL PaaS variables when DB_URL / DB_HOST are not set directly.
if [ -z "${DB_URL:-}" ]; then
    if [ -n "${DATABASE_URL:-}" ]; then
        export DB_URL="${DATABASE_URL}"
    elif [ -n "${MYSQL_URL:-}" ]; then
        export DB_URL="${MYSQL_URL}"
    elif [ -n "${MARIADB_URL:-}" ]; then
        export DB_URL="${MARIADB_URL}"
    fi
fi

[ -z "${DB_HOST:-}" ] && [ -n "${MARIADB_HOST:-}" ] && export DB_HOST="${MARIADB_HOST}"
[ -z "${DB_HOST:-}" ] && [ -n "${MYSQL_HOST:-}" ] && export DB_HOST="${MYSQL_HOST}"
[ -z "${DB_PORT:-}" ] && [ -n "${MARIADB_PORT:-}" ] && export DB_PORT="${MARIADB_PORT}"
[ -z "${DB_PORT:-}" ] && [ -n "${MYSQL_PORT:-}" ] && export DB_PORT="${MYSQL_PORT}"
[ -z "${DB_DATABASE:-}" ] && [ -n "${MARIADB_DATABASE:-}" ] && export DB_DATABASE="${MARIADB_DATABASE}"
[ -z "${DB_DATABASE:-}" ] && [ -n "${MYSQL_DATABASE:-}" ] && export DB_DATABASE="${MYSQL_DATABASE}"
[ -z "${DB_USERNAME:-}" ] && [ -n "${MARIADB_USER:-}" ] && export DB_USERNAME="${MARIADB_USER}"
[ -z "${DB_USERNAME:-}" ] && [ -n "${MARIADB_USERNAME:-}" ] && export DB_USERNAME="${MARIADB_USERNAME}"
[ -z "${DB_USERNAME:-}" ] && [ -n "${MYSQL_USER:-}" ] && export DB_USERNAME="${MYSQL_USER}"
[ -z "${DB_PASSWORD:-}" ] && [ -n "${MARIADB_PASSWORD:-}" ] && export DB_PASSWORD="${MARIADB_PASSWORD}"
[ -z "${DB_PASSWORD:-}" ] && [ -n "${MYSQL_PASSWORD:-}" ] && export DB_PASSWORD="${MYSQL_PASSWORD}"

if [ -z "${DB_CONNECTION:-}" ] && { [ -n "${DB_URL:-}" ] || [ -n "${DB_HOST:-}" ] || [ -n "${DB_DATABASE:-}" ]; }; then
    export DB_CONNECTION="mysql"
fi

echo "==> nginx will listen on ${PORT}"
mkdir -p /run/nginx /var/log/nginx
envsubst '${PORT}' < /etc/nginx/templates/hims.conf.template > /etc/nginx/http.d/hims.conf

echo "==> preparing writable paths"
mkdir -p storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/app/public storage/logs \
         bootstrap/cache

if [ -z "${APP_KEY:-}" ]; then
    echo "!!  APP_KEY is empty — generating a fallback key so the app can boot."    >&2
    echo "!!  Paste a permanent APP_KEY in your host's Environment settings so"    >&2
    echo "!!  sessions and encrypted columns persist across container rebuilds."    >&2
    if [ ! -f storage/app/.generated_app_key ]; then
        php -r "echo 'base64:'.base64_encode(random_bytes(32));" > storage/app/.generated_app_key
    fi
    APP_KEY="$(cat storage/app/.generated_app_key)"
    export APP_KEY
fi

echo "==> db config: driver=${DB_CONNECTION:-unset} host=${DB_HOST:-unset} port=${DB_PORT:-3306} db=${DB_DATABASE:-unset} db_url=$([ -n "${DB_URL:-}" ] && echo set || echo unset)"

# Fails the deploy loudly rather than serving a half-migrated schema. Two
# migrations install MySQL triggers and one installs a view, so the database
# user needs TRIGGER and CREATE VIEW — a permission error surfaces here.
# Wait briefly for attached managed database services (MySQL/MariaDB) to finish booting.
echo "==> running migrations"
attempt=1
until php artisan migrate --force --no-interaction; do
    if [ "${attempt}" -ge 8 ]; then
        echo "!!  migrations failed after ${attempt} attempts" >&2
        exit 1
    fi
    echo "    database not ready yet (attempt ${attempt}/8); retrying in 2s..."
    attempt=$((attempt + 1))
    sleep 2
done

echo "==> caching config, routes and views"
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Re-apply ownership AFTER artisan commands run as root so php-fpm (www-data)
# can write logs, sessions, and compiled views without permission errors.
chown -R www-data:www-data storage bootstrap/cache

# php-fpm backgrounds itself; nginx stays in the foreground so the container's
# lifetime is nginx's lifetime and Render sees the process it is supervising.
echo "==> starting php-fpm and nginx"
php-fpm -D
exec nginx -g 'daemon off;'
