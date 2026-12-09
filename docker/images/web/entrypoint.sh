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

# Let's Encrypt (ACME=yes once DNS points here; the setup wizard switches it on). HTTP-01 through this nginx.
acme() {
  local names=("-d" "$MAIL_HOSTNAME") n
  for n in ${ACME_EXTRA_NAMES:-}; do names+=("-d" "$n"); done
  certbot certonly --webroot -w /var/www/html --non-interactive --agree-tos --keep-until-expiring \
    -m "${ACME_EMAIL:-$ADMIN_EMAIL}" --cert-name gencore --expand "${names[@]}" ${ACME_STAGING:+--staging} || return 1
  local live=/etc/letsencrypt/live/gencore
  if ! cmp -s "$live/fullchain.pem" "$TLS_CERT"; then
    install -m 0644 "$live/fullchain.pem" "$TLS_CERT.new" && install -m 0640 "$live/privkey.pem" "$TLS_KEY.new"
    mv "$TLS_KEY.new" "$TLS_KEY" && mv "$TLS_CERT.new" "$TLS_CERT"
    nginx -s reload
    log "certificate installed for ${names[*]//-d /}"     # postfix/dovecot pick it up through the controller's hourly check
  fi
}
nginx -g 'daemon off;' & ngx=$!
trap 'kill $ngx 2>/dev/null; wait $ngx; exit 0' TERM INT
if [ "${ACME:-no}" = yes ]; then
  ( sleep 5; while true; do acme || log "certificate request failed; retrying in 12 h"; sleep 43200; done ) &
fi
wait $ngx
