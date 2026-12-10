#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Unbound: DNSSEC-validating resolver for Postfix (DANE) and Rspamd (block lists).
set -euo pipefail
install -d -o unbound -g unbound /var/lib/unbound
# fetch or refresh the root trust anchor (falls back to the packaged one when offline)
[ -s /var/lib/unbound/root.key ] || cp /usr/share/dns/root.key /var/lib/unbound/root.key
chown unbound:unbound /var/lib/unbound/root.key
su -s /bin/sh unbound -c 'unbound-anchor -a /var/lib/unbound/root.key' || true
unbound-checkconf /etc/unbound/unbound.conf >/dev/null
exec unbound -d -p -c /etc/unbound/unbound.conf
