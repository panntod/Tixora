#!/usr/bin/env bash
set -e

# Validate the actual environment; never overwrite a conflicting alias.
php /var/www/html/bin/check-config.php
PORT="${PORT:-80}"
echo "[TIXORA] Menyiapkan Apache pada port ${PORT}..."
sed -ri -e "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri -e "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/*.conf

# Migration opt-in; choose direct migrator separately from the least-privilege runtime.
if php -r 'require "/var/www/html/api/helpers/ConfigHelper.php"; exit(ConfigHelper::bool("AUTO_MIGRATE",false)?0:1);'; then
    php /var/www/html/bin/migrate.php
fi
php /var/www/html/bin/check-config.php --database

# Folder upload harus ada dan dapat ditulis web server.
mkdir -p /var/www/html/api/public/uploads /var/www/html/assets/uploads
chown www-data:www-data /var/www/html/api/public/uploads /var/www/html/assets/uploads
chmod 0755 /var/www/html/api/public/uploads /var/www/html/assets/uploads
if ! runuser -u www-data -- test -w /var/www/html/assets/uploads; then
    echo '[TIXORA] ERROR: direktori assets/uploads tidak dapat ditulis.' >&2
    exit 1
fi

echo "[TIXORA] Menjalankan web server pada port ${PORT}..."

# Nonaktifkan MPM ganda yang disuntikkan oleh Railway
a2dismod mpm_event mpm_worker >/dev/null 2>&1 || true
rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* || true
a2enmod mpm_prefork >/dev/null 2>&1 || true

exec apache2-foreground
