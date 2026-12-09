#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Dovecot, plus two helpers that need doveadm and the Maildirs: the web-push daemon and the one-minute task loop
# (snooze, scheduled send, shared-mailbox access). If any of the three stops, the container stops and restarts.
. /usr/local/lib/gencore-entry.sh
render dovecot/dovecot.conf.example /etc/dovecot/dovecot.conf 0644
# the LMTP/auth unix listeners are created on the volume shared with Postfix (mounted at this path here)
install -d -m 0755 /var/spool/postfix/private
install -d -o vmail -g vmail /var/vmail /var/vmail/sieve
cp "$TEMPLATES/sieve/dovecot.sieve" /var/vmail/sieve/dovecot.sieve && chown vmail:vmail /var/vmail/sieve/dovecot.sieve
sievec /var/vmail/sieve/dovecot.sieve
# spam learning (M-13): imapsieve scripts + the pipe helper that posts to Rspamd
install -d -m 0755 /etc/dovecot/sieve-learn
cp "$TEMPLATES"/sieve/learn/* /etc/dovecot/sieve-learn/ && chmod 0755 /etc/dovecot/sieve-learn/gencore-learn
for s in /etc/dovecot/sieve-learn/*.sieve; do sievec "$s"; done
echo "${GENCORE_RSPAMD_CONTROLLER:-http://rspamd:11334}" > /etc/dovecot/gencore-rspamd-controller
render gencore/site.conf.example /etc/gencore/site.conf 0644   # host name etc. for gencore_site (autoconfig, calendar invites)
render zcom-mail/config.ini.example /etc/zcom-mail/config.ini 0600
install -d -o zcommail -g zcommail /var/lib/zcom-mail /var/lib/zcom-mail/scheduled /var/lib/zcom-mail/uploads
install -d -m 0755 "${GENCORE_VAPID_DIR:-/etc/zcom-mail}"
# push keys (also after a restore): private for root (push), public readable by the webmail container
V=${GENCORE_VAPID_DIR:-/etc/zcom-mail}
[ ! -f "$V/vapid_private.pem" ] || { chown root:root "$V/vapid_private.pem"; chmod 0600 "$V/vapid_private.pem"; }
[ ! -f "$V/vapid_public.txt" ] || chmod 0644 "$V/vapid_public.txt"
wait_file "$TLS_CERT"
doveconf -n >/dev/null

install -d /var/log/dovecot /var/spool/rsyslog
pids=()
stop() { kill "${pids[@]}" 2>/dev/null || true; wait; exit 0; }
trap stop TERM INT
rsyslogd -n -iNONE -f /etc/rsyslog.conf & pids+=($!)
sleep 1
dovecot -F & pids+=($!)
cd /opt/gencore/webmail
python3 -m zcommail.push & pids+=($!)
( while sleep 60; do python3 -m zcommail.snoozer || log "task loop run failed"; done ) & pids+=($!)
wait -n
log "a process stopped; stopping the container"
kill "${pids[@]}" 2>/dev/null || true
exit 1
