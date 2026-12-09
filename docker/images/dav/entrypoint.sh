#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Radicale (CalDAV/CardDAV): signs users in against Dovecot over IMAPS, served by nginx at /dav/.
. /usr/local/lib/gencore-entry.sh
render radicale/config.example /etc/radicale/config 0644
install -d -o radicale -g radicale /var/lib/radicale /var/lib/radicale/collections
chown -R radicale:radicale /var/lib/radicale        # restored data may come with other owners
trust_local_cert
# a copy of the log for the guard's gencore-dav jail (failed logins), on the shared volume
touch /var/log/radicale.log
exec runuser -u radicale -- python3 -m radicale --config /etc/radicale/config 2>&1 | tee -a /var/log/radicale.log
