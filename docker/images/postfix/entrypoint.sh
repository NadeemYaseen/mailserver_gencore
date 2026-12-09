#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Postfix: render main.cf, master.cf and the SQL maps, then run in the foreground (logs to stdout).
. /usr/local/lib/gencore-entry.sh
render postfix/main.cf /etc/postfix/main.cf 0644
render postfix/master.cf /etc/postfix/master.cf 0644
render postfix/mysql /etc/postfix/mysql
chown root:postfix /etc/postfix/mysql/*.cf && chmod 0640 /etc/postfix/mysql/*.cf
postconf -e "maillog_file = /dev/stdout"
postconf -F '*/*/chroot = n'                 # the container is the isolation; a chroot would need copied files
[ -f /etc/aliases ] || printf 'postmaster: root\nroot: %s\n' "$ADMIN_EMAIL" > /etc/aliases
newaliases
# Dovecot's LMTP and auth sockets live on the shared volume; same paths as on a single server
install -d -o postfix -g root -m 0700 /var/spool/postfix/private
for s in dovecot-lmtp dovecot-auth; do ln -sfn "/run/dovecot-sockets/$s" "/var/spool/postfix/private/$s"; done
wait_file "$TLS_CERT"
postfix check
exec postfix start-fg
