#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# gencore-web-apply [--no-reload]: who may open /admin. The setup wizard's list (settings volume) wins over
# ADMIN_ALLOW in .env (spaces or commas); default the private ranges. Run at start and by the controller.
set -euo pipefail
F=/var/lib/gencore/settings/admin-allow
if [ -s "$F" ]; then src="the setup wizard"; nets=$(cat "$F")
else src="ADMIN_ALLOW in .env"; nets=$(echo "${ADMIN_ALLOW:-10.0.0.0/8 172.16.0.0/12 192.168.0.0/16}" | tr ',' ' '); fi
out=/etc/nginx/snippets/gencore-admin-allow.conf
{ echo "# from $src"; for n in $nets; do [[ "$n" =~ ^[0-9a-fA-F:.]+(/[0-9]+)?$ ]] && echo "allow $n;"; done; } > "$out.new"
mv "$out.new" "$out"
[ "${1:-}" = --no-reload ] || { nginx -t -q && nginx -s reload; }
