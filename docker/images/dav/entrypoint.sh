#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Radicale (CalDAV/CardDAV): signs users in against Dovecot over IMAPS, served by nginx at /dav/.
. /usr/local/lib/gencore-entry.sh
render radicale/config.example /etc/radicale/config 0644
install -d -o radicale -g radicale /var/lib/radicale /var/lib/radicale/collections
trust_local_cert
exec runuser -u radicale -- python3 -m radicale --config /etc/radicale/config
