#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# nginx: HTTPS for the webmail, the admin panel and CalDAV/CardDAV.
. /usr/local/lib/gencore-entry.sh
render nginx/site.conf /etc/nginx/sites-enabled/gencore.conf
render nginx/templates /etc/nginx/templates
render nginx/conf.d /etc/nginx/conf.d
render nginx/snippets/zcom-mail-app-access.conf /etc/nginx/snippets/zcom-mail-app-access.conf
gencore-web-apply --no-reload      # who may open /admin
install -d /var/www/html
wait_file "$TLS_CERT"
nginx -t -q

# Let's Encrypt (ACME=yes once DNS points here; the setup wizard switches it on). HTTP-01 through this nginx.
acme() {
  local names=("-d" "$MAIL_HOSTNAME") n
  for n in ${ACME_EXTRA_NAMES:-}; do names+=("-d" "$n"); done
  # mta-sts.<domain> / autoconfig.<domain> that point here (written hourly by the controller, M-11)
  if [ -s /var/lib/gencore/settings/acme-names ]; then
    while read -r n; do [[ "$n" =~ ^[a-z0-9.-]+$ ]] && names+=("-d" "$n"); done < /var/lib/gencore/settings/acme-names
  fi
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
# on with ACME=yes in .env, or from the setup wizard (a flag on the settings volume, checked every 30 s)
(
  sleep 5
  while true; do
    if [ "${ACME:-no}" = yes ] || [ -f /var/lib/gencore/settings/acme ]; then
      acme || log "certificate request failed; retrying in 12 h"
      # wait 12 h, or less when the list of extra names changes
      seen=$(cat /var/lib/gencore/settings/acme-names 2>/dev/null || true)
      for _ in $(seq 1440); do
        sleep 30
        [ "$(cat /var/lib/gencore/settings/acme-names 2>/dev/null || true)" = "$seen" ] || break
      done
    else
      sleep 30
    fi
  done
) &
wait $ngx
