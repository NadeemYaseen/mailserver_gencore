#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# One-shot setup before the other services start; safe on every start:
#   database schema (gencore-migrate) and users, a self-signed certificate until ACME has one, the DKIM key.
. /usr/local/lib/gencore-entry.sh
: "${DB_ROOT_PASSWORD:?DB_ROOT_PASSWORD is not set}"
export MYSQL_PWD=$DB_ROOT_PASSWORD MARIADB="mariadb -h mariadb -u root" GENCORE_SQL_DIR=/usr/share/gencore/sql
wait_for mariadb 3306
for i in $(seq 60); do $MARIADB -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 2; done
gencore-migrate
gencore-render --defaults "$DEFAULTS" /usr/share/gencore/sql/users.sql.template /tmp/users.sql
$MARIADB < /tmp/users.sql && rm -f /tmp/users.sql
log "database ready"

if [ ! -s "$TLS_CERT" ]; then
  install -d -m 0755 "$(dirname "$TLS_CERT")"
  openssl req -x509 -newkey rsa:2048 -nodes -days 90 -subj "/CN=$MAIL_HOSTNAME" -addext "subjectAltName=DNS:$MAIL_HOSTNAME" \
    -keyout "$TLS_KEY" -out "$TLS_CERT" 2>/dev/null
  chmod 0644 "$TLS_CERT"; chmod 0640 "$TLS_KEY"
  log "self-signed certificate for $MAIL_HOSTNAME (replaced by Let's Encrypt in the setup wizard)"
fi

K=/var/lib/rspamd/dkim/$PRIMARY_DOMAIN.dkim.key
if [ ! -s "$K" ]; then
  install -d -m 0750 /var/lib/rspamd/dkim
  openssl genrsa -out "$K" 2048 2>/dev/null
  pub=$(openssl rsa -in "$K" -pubout 2>/dev/null | grep -v '^-----' | tr -d '\n')
  echo "dkim._domainkey.$PRIMARY_DOMAIN. IN TXT \"v=DKIM1; k=rsa; p=$pub\"" > "/var/lib/rspamd/dkim/$PRIMARY_DOMAIN.dkim.txt"
  log "DKIM key created for $PRIMARY_DOMAIN (publish dkim/$PRIMARY_DOMAIN.dkim.txt)"
fi
log "init done"
