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
# spam learning (M-13): Dovecot (fixed address) posts the messages users move into/out of Junk to the controller.
# The controller trusts that one address without a password; port 11334 is not published outside the network.
cat >> /etc/rspamd/local.d/worker-controller.inc <<'EOC'
bind_socket = "*:11334";
secure_ip = ["127.0.0.1", "::1", "172.30.0.30"];
EOC
if [ "${CLAMAV:-no}" = yes ]; then
  sed -i 's#servers = .*#servers = "clamd:3310";#' /etc/rspamd/local.d/antivirus.conf
else
  rm -f /etc/rspamd/local.d/antivirus.conf    # virus scanning off (small servers): enable with CLAMAV=yes
fi
if [ "${OLEFY:-yes}" = no ]; then   # Office macro scanning (M-12)
  rm -f /etc/rspamd/local.d/external_services.conf /etc/rspamd/local.d/external_services_group.conf
else
  sed -i 's#servers = "127.0.0.1:10055"#servers = "olefy:10055"#' /etc/rspamd/local.d/external_services.conf
fi
# limits map: written by the cron container through the shared volume; an empty map means defaults only
install -d /var/lib/gencore/maps
for m in gencore_limits gencore_lists gencore_spam gencore_dlp gencore_mailtext gencore_attach gencore_bec; do   # limits; lists; spam; DLP, disclaimers, attachments (v0.4); impersonation (S-04)
  touch "/var/lib/gencore/maps/$m.map"      # the plugins read them here (see their MAP)
  rm -f "/etc/rspamd/local.d/$m.map"        # old symlinks: not re-read after the file is replaced
done
install -d -o _rspamd -g _rspamd /var/lib/rspamd /var/lib/rspamd/dkim
[ -f /var/lib/rspamd/dkim/selectors.map ] || echo '# domain selector (gencore-dkim)' > /var/lib/rspamd/dkim/selectors.map
chown -R _rspamd:_rspamd /var/lib/rspamd /etc/rspamd/local.d
wait_for redis 6379
rspamadm configtest >/dev/null
exec rspamd -f -u _rspamd -g _rspamd
