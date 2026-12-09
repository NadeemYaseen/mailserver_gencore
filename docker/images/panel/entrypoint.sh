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
install -d -m 0770 -g www-data /var/lib/gencore/incoming
cat > /etc/php/8.4/fpm/conf.d/90-gencore.ini <<'INI'
; setup wizard: backup uploads
upload_max_filesize = 4G
post_max_size = 4G
upload_tmp_dir = /var/lib/gencore/incoming
max_input_time = 900
INI
wait_for mariadb 3306
exec php-fpm8.4 -F
