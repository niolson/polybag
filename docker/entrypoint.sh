#!/bin/bash
set -e

# Fix ownership on mounted files and directories (volume mounts bypass Dockerfile permissions)
chown www-data:www-data storage/app/private/qz-private-key.pem 2>/dev/null || true
chown -R www-data:www-data storage/app/private/ssh storage/app/private/archives storage/app/public 2>/dev/null || true

# Size the worker pool from PHP_FPM_MAX_CHILDREN. Written here, not at build
# time, so changing it takes a container recreate rather than a rebuild; and
# first, so a bad value stops the container before it migrates anything.
bash /usr/local/bin/php-fpm-pool.sh > /usr/local/etc/php-fpm.d/zz-polybag-pool.conf

# Wait for database connection before migrating
count=0
until php artisan db:monitor --databases=mysql > /dev/null 2>&1 || [ $count -ge 30 ]; do
    echo "Waiting for database... ($count/30)"
    sleep 2
    count=$((count + 1))
done

if [ $count -ge 30 ]; then
    echo "WARNING: Database not reachable after 60s, attempting migrate anyway..."
fi

php artisan migrate --force
php artisan app:sync-reference-data
php artisan db:encrypt-tables || true
php artisan optimize

exec php-fpm
