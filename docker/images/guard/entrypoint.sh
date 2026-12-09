#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Guard: fail2ban on the host network. Reads the shared logs, bans with nftables in prerouting (before Docker's
# port forwarding), records bans in the database for the panel. Needs NET_ADMIN.
. /usr/local/lib/gencore-entry.sh
: "${DB_PASS_MAINT:?}"
# the host network cannot resolve container names: the database has a fixed address on the stack network
export GENCORE_DB_HOST=${GENCORE_DB_HOST:-172.30.0.5} GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT
[ -s /etc/fail2ban/jail.d/gencore.local ] || cp /usr/share/gencore/guard/jail.local /etc/fail2ban/jail.d/gencore.local
install -d /var/log/dovecot /var/log/zcom-mail /var/run/fail2ban
for f in /var/log/mail.log /var/log/dovecot/imap.log /var/log/dovecot/pop3.log /var/log/dovecot/dovecot.log \
         /var/log/zcom-mail/auth.log /var/log/radicale.log; do [ -e "$f" ] || touch "$f"; done
fail2ban-client -t >/dev/null
exec fail2ban-server -f -x --logtarget STDOUT
