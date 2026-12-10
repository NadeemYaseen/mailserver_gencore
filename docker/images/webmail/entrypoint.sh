#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Webmail API (FastAPI/uvicorn) behind nginx at /app/api/. Push and the task loop run in the dovecot container.
. /usr/local/lib/gencore-entry.sh
render gencore/site.conf.example /etc/gencore/site.conf 0644   # host name etc. for gencore_site (autoconfig, calendar invites)
render zcom-mail/config.ini.example /etc/zcom-mail/config.ini 0640
chgrp zcommail /etc/zcom-mail/config.ini
install -d -o zcommail -g zcommail /var/lib/zcom-mail /var/lib/zcom-mail/uploads /var/lib/zcom-mail/icons \
  /var/lib/zcom-mail/scheduled /var/log/zcom-mail
chown -R zcommail:zcommail /var/lib/zcom-mail /var/log/zcom-mail     # restored data may come with other owners
trust_local_cert
wait_for mariadb 3306
[[ "${WEBMAIL_WORKERS:-2}" =~ ^[1-9][0-9]?$ ]] || { log "WEBMAIL_WORKERS must be 1-99"; exit 1; }
export GENCORE_REDIS
cd /opt/gencore/webmail
exec runuser -u zcommail -- python3 -m uvicorn zcommail.main:app --host 0.0.0.0 --port 8095 --workers "${WEBMAIL_WORKERS:-2}" \
  --proxy-headers --forwarded-allow-ips "${WEB_IP:-172.30.0.10}" --no-server-header --log-level warning --timeout-graceful-shutdown 5
