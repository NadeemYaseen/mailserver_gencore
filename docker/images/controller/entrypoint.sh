#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Controller: the panel's root actions (gencore-controller on a Unix socket shared with the panel) and the scheduled
# jobs (cron). The only container with the Docker socket: postqueue, doveadm, ... are forwarded to their containers.
. /usr/local/lib/gencore-entry.sh
: "${DB_ROOT_PASSWORD:?}" "${DB_PASS_MAINT:?}"
docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$(cat /etc/hostname)" > /run/gencore-project
export GENCORE_PROJECT; GENCORE_PROJECT=$(cat /run/gencore-project)

K=${GENCORE_CONTROLLER_KEY:?}
install -d -m 0750 -g www-data "$(dirname "$K")"
if [ ! -s "$K" ]; then (umask 027; head -c 48 /dev/urandom | base64 > "$K"); fi
chown root:www-data "$K"; chmod 0640 "$K"
install -d -m 0750 -g www-data /run/gencore

render email-panel/alerts.cnf.example /etc/email-panel/alerts.cnf 0600
render gencore/site.conf.example /etc/gencore/site.conf 0644
(umask 077; printf '[client]\nhost=mariadb\nuser=root\npassword=%s\n' "$DB_ROOT_PASSWORD" > /root/.my.cnf)
install -d /var/lib/email-panel /var/cache/email-panel /var/log/dovecot /var/log/zcom-mail /var/lib/gencore
install -d -o vmail -g vmail /var/vmail
install -d -m 0750 -g www-data /var/backups/gencore
install -d -m 0770 -g www-data /var/lib/gencore/incoming
[ -s /etc/gencore/backup.passphrase ] || log "warning: no backup passphrase (docker/backup.passphrase): backups cannot run"

(umask 077; cat > /etc/cron.d/gencore <<CRON
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
GENCORE_DB_HOST=mariadb
GENCORE_DB_USER=gencore_maint
GENCORE_DB_PASSWORD=$DB_PASS_MAINT
GENCORE_LIMITS_MAP=/var/lib/gencore/maps/gencore_limits.map
GENCORE_REDIS_HOST=redis
GENCORE_PROJECT=$GENCORE_PROJECT
*/2 * * * * root email-panel-alerts >>/proc/1/fd/1 2>&1
1-59/2 * * * * root email-panel-indexer >>/proc/1/fd/1 2>&1
* * * * * root gencore-ratelimit-sync >>/proc/1/fd/1 2>&1
* * * * * root gencore-quarantine run >>/proc/1/fd/1 2>&1
* * * * * root gencore-watchdog run >>/proc/1/fd/1 2>&1
*/15 * * * * root gencore-quota-notify run >>/proc/1/fd/1 2>&1
* * * * * root gencore-import worker >>/proc/1/fd/1 2>&1
* * * * * root gencore-ldap sync --if-due >>/proc/1/fd/1 2>&1
*/5 * * * * root gencore-ldap apply --if-changed >/dev/null 2>&1
* * * * * root gencore-dlp run >>/proc/1/fd/1 2>&1
40 3 * * * root gencore-retention run >>/proc/1/fd/1 2>&1
35 3 * * * root gencore-secure purge >>/proc/1/fd/1 2>&1
* * * * * root gencore-webhooks run >>/proc/1/fd/1 2>&1
* * * * * root gencore-archive ingest >>/proc/1/fd/1 2>&1
17 4 3 * * root [ "${GENCORE_GEO:-1}" = 0 ] || email-panel-geoupdate >>/proc/1/fd/1 2>&1
0 7 * * * root gencore-quarantine digest >>/proc/1/fd/1 2>&1
0 9 * * 1 root gencore-in -u www-data panel php /opt/www/email-admin/report-cli.php >>/proc/1/fd/1 2>&1
7 * * * * root gencore-in -u www-data panel php /opt/www/email-admin/usage-cli.php >/dev/null 2>&1
40 3 * * * root gencore-purge-deleted >>/proc/1/fd/1 2>&1
5 * * * * root gencore-cert-reload >>/proc/1/fd/1 2>&1
35 * * * * root gencore-acme-names >>/proc/1/fd/1 2>&1
20 * * * * root HOME=/root gencore-backup scheduled >>/proc/1/fd/1 2>&1
15 0 * * * root logrotate -s /var/lib/gencore/logrotate.state /etc/gencore/logrotate.conf >>/proc/1/fd/1 2>&1
CRON
)
# the same values for the controller daemon's helpers
export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT
export GENCORE_LIMITS_MAP=/var/lib/gencore/maps/gencore_limits.map GENCORE_REDIS_HOST=redis
wait_for mariadb 3306
gencore-ratelimit-sync || log "first rate-limit sync failed (retried every minute)"
gencore-cert-reload || true

pids=()
stop() { kill "${pids[@]}" 2>/dev/null || true; wait; exit 0; }
trap stop TERM INT
cron -f & pids+=($!)
# IP locations (Mail Log, Security Center map): fetch DB-IP Lite once, in the background; GENCORE_GEO=0 turns it off
[ "${GENCORE_GEO:-1}" = 0 ] || [ -s /var/lib/email-panel/geo/city.mmdb ] || (email-panel-geoupdate >/proc/1/fd/1 2>&1 &)
gencore-controller & pids+=($!)
wait -n
log "a process stopped; stopping the container"
kill "${pids[@]}" 2>/dev/null || true
exit 1
