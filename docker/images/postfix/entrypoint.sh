#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Postfix: render main.cf, master.cf and the SQL maps, then run in the foreground (logs to stdout).
. /usr/local/lib/gencore-entry.sh
render postfix/main.cf /etc/postfix/main.cf 0644
render postfix/master.cf /etc/postfix/master.cf 0644
render postfix/mysql /etc/postfix/mysql
chown root:postfix /etc/postfix/mysql/*.cf && chmod 0640 /etc/postfix/mysql/*.cf
# mailing lists (I-04): the list engine's database login and site settings (host name for links)
install -d -m 0755 /etc/gencore
render gencore/list.cnf.example /etc/gencore/list.cnf 0640
chgrp gencore-list /etc/gencore/list.cnf
render gencore/site.conf.example /etc/gencore/site.conf 0644
# logs: rsyslog writes /var/log/mail.log on the shared volume (same file and format as a single server) and stdout
install -d /var/log /var/spool/rsyslog
rsyslogd -n -iNONE -f /etc/rsyslog.conf &
# mail archive (C-08): switched on in the panel; the controller leaves the journal address on the settings volume
if [ -s /var/lib/gencore/settings/archive-journal ]; then postconf -e "always_bcc=$(head -1 /var/lib/gencore/settings/archive-journal)"; fi
postconf -F '*/*/chroot = n'                 # the container is the isolation; a chroot would need copied files
[ -f /etc/aliases ] || printf 'postmaster: root\nroot: %s\n' "$ADMIN_EMAIL" > /etc/aliases
newaliases
# Dovecot's LMTP and auth sockets live on the shared volume; same paths as on a single server
install -d -o postfix -g root -m 0700 /var/spool/postfix/private
for s in dovecot-lmtp dovecot-auth; do ln -sfn "/run/dovecot-sockets/$s" "/var/spool/postfix/private/$s"; done
# DANE: let the C library pass on the resolver's DNSSEC "authenticated" flag
grep -q 'trust-ad' /etc/resolv.conf || echo 'options trust-ad' >> /etc/resolv.conf || true
wait_file "$TLS_CERT"
postfix check
exec postfix start-fg
