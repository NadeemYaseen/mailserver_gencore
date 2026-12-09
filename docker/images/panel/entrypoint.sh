#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Admin panel: PHP-FPM on :9000 for nginx. Its configs are rendered here only (the web image has none).
. /usr/local/lib/gencore-entry.sh
P=/opt/www/email-admin
for f in config ext-config f2b-config sec-config; do
  gencore-render --defaults "$DEFAULTS" --mode 0640 "$P/$f.php.example" "$P/$f.php"
  chown root:www-data "$P/$f.php"
done
render gencore/site.conf.example /etc/gencore/site.conf 0644
wait_for mariadb 3306
exec php-fpm8.4 -F
