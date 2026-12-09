#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# nginx: HTTPS for the webmail, the admin panel and CalDAV/CardDAV.
. /usr/local/lib/gencore-entry.sh
render nginx/site.conf /etc/nginx/sites-enabled/gencore.conf
render nginx/templates /etc/nginx/templates
render nginx/conf.d /etc/nginx/conf.d
render nginx/snippets/zcom-mail-app-access.conf /etc/nginx/snippets/zcom-mail-app-access.conf
# who may open /admin: ADMIN_ALLOW (spaces or commas), default the private ranges
{ echo "# from ADMIN_ALLOW in .env"; for n in $(echo "${ADMIN_ALLOW:-10.0.0.0/8 172.16.0.0/12 192.168.0.0/16}" | tr ',' ' '); do echo "allow $n;"; done; } \
  > /etc/nginx/snippets/gencore-admin-allow.conf
install -d /var/www/html
wait_file "$TLS_CERT"
nginx -t -q
exec nginx -g 'daemon off;'
