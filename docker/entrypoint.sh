#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-only
set -eu
if [ "${1:-}" = "apache2-foreground" ]; then
    if [ "${PANEL_REQUIRE_INSTALLED:-0}" = 1 ]; then
        php /var/www/panel/bin/console.php upgrade:check
    fi
    mkdir -p /var/www/panel/storage/logs
    chown -R www-data:www-data /var/www/panel/storage
    if [ ! -f /var/www/panel/storage/installed.lock ]; then
        php /var/www/panel/bin/console.php install:token
    else
        php /var/www/panel/bin/console.php migrate
    fi
    chown -R www-data:www-data /var/www/panel/storage
fi
exec "$@"
