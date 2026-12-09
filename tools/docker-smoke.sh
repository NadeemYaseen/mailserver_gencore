#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# End-to-end test of the Docker stack (roadmap D-02), for CI or a test machine. Never on a production host:
# it publishes the mail ports and deletes its volumes at the end.
#   tools/docker-smoke.sh            build, start, test, stop and remove everything
#   KEEP=1 tools/docker-smoke.sh     leave the stack running afterwards
# Checks: services start; SMTP submission with AUTH; delivery over LMTP; IMAP; DKIM signature; HTTPS for the new and
# old webmail, the webmail API sign-in, the admin panel; CalDAV.
set -euo pipefail
cd "$(dirname "$0")/../docker"
DC=(docker compose -p gencore-smoke)
DOMAIN=gencore.test HOST=mail.gencore.test USER1=alice@gencore.test USER2=bob@gencore.test
PASS=$(openssl rand -hex 12)
fail() { echo "FAIL: $*" >&2; "${DC[@]}" ps -a >&2 || true; "${DC[@]}" logs --tail 80 >&2 || true; exit 1; }
cleanup() { [ "${KEEP:-0}" = 1 ] || { "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; rm -f .env backup.passphrase; rm -rf "${BK:-/nonexistent}"; }; }
trap cleanup EXIT

export GENCORE_PROJECT=gencore-smoke GENCORE_BACKUP_PASSPHRASE
GENCORE_BACKUP_PASSPHRASE=$(openssl rand -hex 24)
rm -f .env
echo "== install (./gencore install)"
../gencore install --yes --hostname "$HOST" --domain "$DOMAIN" || fail "gencore install"

# every long-running service up (and healthy where it has a check)
for i in $(seq 90); do
  bad=$("${DC[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
  [ -z "$bad" ] && break
  sleep 5
done
[ -z "$bad" ] || fail "services not ready: $bad"
[ "$("${DC[@]}" ps -a --format '{{.Service}} {{.ExitCode}}' | awk '$1 == "init" {print $2}')" = 0 ] || fail "init did not finish"
echo "services ready"

echo "== mailboxes"
HASH=$("${DC[@]}" exec -T dovecot doveadm pw -s ARGON2ID -p "$PASS")
ROOTPW=$(grep '^DB_ROOT_PASSWORD=' .env | cut -d= -f2)
sql() { "${DC[@]}" exec -T -e MYSQL_PWD="$ROOTPW" mariadb mariadb -u root vmail -e "$1"; }
sql_q() { "${DC[@]}" exec -T -e MYSQL_PWD="$ROOTPW" mariadb mariadb -u root -N -B -e "$1"; }
sql "INSERT INTO domain (domain, transport, active, created) VALUES ('$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', 1, NOW())"
for u in $USER1 $USER2; do
  l=${u%@*}
  sql "INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
       VALUES ('$u', '$HASH', '$l', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/${l:0:1}/${l:1:1}/${l:2:1}/$l/', 1024, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1)"
done

echo "== mail: submission, delivery, IMAP, DKIM"
python3 - "$USER1" "$USER2" "$PASS" <<'EOF'
import imaplib, smtplib, ssl, sys, time
from email.message import EmailMessage
u1, u2, pw = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
m = EmailMessage(); m["From"] = u1; m["To"] = u2; m["Subject"] = "smoke %d" % time.time(); m.set_content("hello from the smoke test")
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(u1, pw); s.send_message(m)
# unauthenticated relay must be refused
try:
    with smtplib.SMTP("127.0.0.1", 25, timeout=30) as s:
        s.sendmail("someone@outside.example", ["victim@elsewhere.example"], "Subject: relay\n\nx")
    sys.exit("open relay: port 25 accepted mail for another domain")
except smtplib.SMTPRecipientsRefused:
    print("relay refused: ok")
for i in range(60):
    with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
        im.login(u2, pw); im.select("INBOX")
        typ, ids = im.search(None, "SUBJECT", '"%s"' % m["Subject"])
        if ids[0]:
            msg = im.fetch(ids[0].split()[-1], "(RFC822.HEADER)")[1][0][1].decode()
            assert "DKIM-Signature:" in msg, "no DKIM signature"
            print("delivered, IMAP ok, DKIM-signed")
            break
    time.sleep(2)
else:
    sys.exit("mail not delivered within 120 s")
EOF
[ $? -eq 0 ] || fail "mail path"

echo "== web"
code() { curl -sk -o /dev/null -w '%{http_code}' --resolve "$HOST:443:127.0.0.1" "$@"; }
[ "$(code "https://$HOST/app-next/")" = 200 ] || fail "new webmail"
[ "$(code "https://$HOST/app/")" = 200 ] || fail "old webmail"
[ "$(code -L "https://$HOST/admin")" = 200 ] || fail "admin panel"
page=$(curl -skL --resolve "$HOST:443:127.0.0.1" "https://$HOST/admin")      # not piped into grep -q: SIGPIPE + pipefail
grep -qi "<form" <<<"$page" || fail "admin sign-in form"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" = 200 ] || fail "webmail sign-in"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"wrong-$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" != 200 ] || fail "wrong password accepted"
dav=$(code -u "$USER1:$PASS" -X PROPFIND -H 'Depth: 0' "https://$HOST/dav/$USER1/")
[ "$dav" = 207 ] || fail "CalDAV (HTTP $dav)"
echo "web ok"
echo "== controller, scheduled jobs, logs"
# panel -> controller (HMAC socket) -> postqueue in the postfix container
q=$("${DC[@]}" exec -T panel php -r 'require "/opt/www/email-admin/controller-lib.php"; echo json_encode(controller_json("tool", ["queue"]));')
echo "$q" | grep '"ok":true' >/dev/null || fail "controller queue call: $q"
"${DC[@]}" exec -T panel php -r 'require "/opt/www/email-admin/controller-lib.php"; echo json_encode(controller_call("nope", []));' | grep error >/dev/null || fail "controller accepted an unknown helper"
"${DC[@]}" exec -T controller grep -q "postfix/smtpd" /var/log/mail.log || fail "mail.log on the shared volume"
"${DC[@]}" exec -T controller grep -q "imap-login" /var/log/dovecot/imap.log || fail "dovecot imap.log on the shared volume"
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; email-panel-indexer && email-panel-alerts' || fail "indexer/alerts run"
"${DC[@]}" exec -T rspamd grep -q '@\.' /etc/rspamd/local.d/gencore_limits.map || fail "rate-limit map not written"
"${DC[@]}" exec -T controller systemctl is-active postfix dovecot nginx mariadb >/dev/null || fail "service states"
echo "controller ok"

echo "== guard"
"${DC[@]}" exec -T guard fail2ban-client status | grep 'postfix, dovecot' >/dev/null || "${DC[@]}" exec -T guard fail2ban-client status | grep 'dovecot' >/dev/null || fail "fail2ban jails"
"${DC[@]}" exec -T guard fail2ban-client set dovecot banip 203.0.113.9 >/dev/null
sleep 2
"${DC[@]}" exec -T guard nft list ruleset | grep '203.0.113.9' >/dev/null || fail "ban not in nftables"
"${DC[@]}" exec -T guard nft list ruleset | grep 'hook prerouting' >/dev/null || fail "ban chain is not in prerouting"
[ "$(sql_q "SELECT COUNT(*) FROM fail2ban.banned WHERE ip='203.0.113.9'")" = 1 ] || fail "ban not recorded in the database"
"${DC[@]}" exec -T guard fail2ban-client set dovecot unbanip 203.0.113.9 >/dev/null
echo "guard ok"

echo "== backup, wipe, restore (./gencore backup / restore)"
dkim_before=$("${DC[@]}" exec -T rspamd cat "/var/lib/rspamd/dkim/$DOMAIN.dkim.txt")
BK=$(mktemp -d)
../gencore backup --out "$BK" || fail "gencore backup"
f=$(ls "$BK"/*.tar.zst.gpg)
GENCORE_BACKUP_PASSPHRASE=wrong ../gencore restore "$f" --yes >/dev/null 2>&1 && fail "restore accepted a wrong passphrase"
../gencore restore "$f" --yes || fail "gencore restore"
[ "$("${DC[@]}" exec -T rspamd cat "/var/lib/rspamd/dkim/$DOMAIN.dkim.txt")" = "$dkim_before" ] || fail "DKIM key changed by the restore"
n=$("${DC[@]}" exec -T dovecot doveadm -f flow mailbox status -u "$USER2" messages INBOX | sed 's/.*messages=//')
[ "${n:-0}" -ge 1 ] || fail "mail lost in the restore (INBOX messages: $n)"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" = 200 ] || fail "webmail sign-in after restore"
echo "restore ok"
echo "ALL CHECKS PASSED"
