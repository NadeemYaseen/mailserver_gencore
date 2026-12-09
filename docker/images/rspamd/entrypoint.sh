#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Rspamd: spam filter, DKIM/ARC signing and the GenCore sending limits; milter on :11332 for Postfix.
. /usr/local/lib/gencore-entry.sh
: "${RSPAMD_UI_PASSWORD:?RSPAMD_UI_PASSWORD is not set}"
RSPAMD_UI_PASSWORD_HASH=$(rspamadm pw -p "$RSPAMD_UI_PASSWORD")
export RSPAMD_UI_PASSWORD_HASH
for f in "$TEMPLATES"/rspamd/*; do
  [ -f "$f" ] || continue
  n=$(basename "$f" .example)
  render "rspamd/$(basename "$f")" "/etc/rspamd/local.d/$n" 0640
done
render rspamd/lua.local.d /etc/rspamd/lua.local.d
echo 'type = "console";' > /etc/rspamd/local.d/logging.inc
if [ "${CLAMAV:-no}" = yes ]; then
  sed -i 's#servers = .*#servers = "clamd:3310";#' /etc/rspamd/local.d/antivirus.conf
else
  rm -f /etc/rspamd/local.d/antivirus.conf    # virus scanning off (small servers): enable with CLAMAV=yes
fi
# limits map: written by the cron container through the shared volume; an empty map means defaults only
install -d /var/lib/gencore/maps
for m in gencore_limits gencore_lists; do      # sending limits; allow/block lists (M-02)
  touch "/var/lib/gencore/maps/$m.map"
  ln -sfn "/var/lib/gencore/maps/$m.map" "/etc/rspamd/local.d/$m.map"
done
install -d -o _rspamd -g _rspamd /var/lib/rspamd /var/lib/rspamd/dkim
[ -f /var/lib/rspamd/dkim/selectors.map ] || echo '# domain selector (gencore-dkim)' > /var/lib/rspamd/dkim/selectors.map
chown -R _rspamd:_rspamd /var/lib/rspamd /etc/rspamd/local.d
wait_for redis 6379
rspamadm configtest >/dev/null
exec rspamd -f -u _rspamd -g _rspamd
