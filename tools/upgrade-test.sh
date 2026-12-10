#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Upgrade test and restore drill (roadmap G-04), for CI or a test machine. Never on a production host: it publishes
# the mail ports and deletes its volumes at the end.
#   tools/upgrade-test.sh FROM_REF        e.g. v0.2.0, or a commit
# 1. installs FROM_REF (a git worktree), adds a mailbox, mail, a calendar event, panel settings; makes a backup
# 2. updates that install in place to this checkout (./gencore update): every service healthy, all migrations
#    recorded, data still there, mail still flows
# 3. restore drill: wipes everything, restores the old version's backup into the new version, checks again
set -euo pipefail
FROM=${1:?usage: tools/upgrade-test.sh FROM_REF}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
OLD=$(mktemp -d)/old
DC=(docker compose -p gencore-upg)
DOMAIN=upgrade.test HOST=mail.upgrade.test USER1=ann@upgrade.test USER2=ben@upgrade.test
PASS=$(openssl rand -hex 12)
export GENCORE_PROJECT=gencore-upg GENCORE_BACKUP_PASSPHRASE GENCORE_NO_PULL=1
GENCORE_BACKUP_PASSPHRASE=$(openssl rand -hex 24)
BK=$(mktemp -d)

fail() { echo "FAIL: $*" >&2; (cd "$ROOT/docker" && "${DC[@]}" ps -a >&2 && "${DC[@]}" logs --tail 60 >&2) || true; exit 1; }
cleanup() {
  [ "${KEEP:-0}" = 1 ] && return
  (cd "$ROOT/docker" && "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1) || true
  rm -f "$ROOT/docker/.env" "$ROOT/docker/backup.passphrase"; rm -rf "$BK"
  git -C "$ROOT" worktree remove --force "$OLD" >/dev/null 2>&1 || true
}
trap cleanup EXIT
[ -e "$ROOT/docker/.env" ] && { echo "docker/.env exists: this checkout has an install; use a clean checkout" >&2; exit 2; }

wait_healthy() {
  local bad=""
  for _ in $(seq "${1:-90}"); do
    bad=$("${DC[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
    [ -z "$bad" ] && return 0
    sleep 5
  done
  fail "services not ready: $bad"
}
rootpw() { grep '^DB_ROOT_PASSWORD=' .env | cut -d= -f2; }
sql_q() { "${DC[@]}" exec -T -e MYSQL_PWD="$(rootpw)" mariadb mariadb -u root -N -B -e "$1"; }
code() { curl -sk -o /dev/null -w '%{http_code}' --resolve "$HOST:443:127.0.0.1" "$@"; }
inbox() { "${DC[@]}" exec -T dovecot doveadm -f flow mailbox status -u "$1" messages INBOX | sed 's/.*messages=//'; }

check_data() {   # $1 = when
  [ "$(sql_q "SELECT COUNT(*) FROM vmail.mailbox WHERE domain = '$DOMAIN'")" = 2 ] || fail "$1: mailboxes lost"
  [ "$(inbox "$USER2")" -ge 1 ] 2>/dev/null || fail "$1: mail lost (INBOX of $USER2: $(inbox "$USER2"))"
  [ "$(sql_q "SELECT v FROM emailpanel.settings WHERE k = 'upgrade_test'")" = "$FROM" ] || fail "$1: panel settings lost"
  [ "$(code -u "$USER1:$PASS" -X PROPFIND -H 'Depth: 0' "https://$HOST/dav/$USER1/")" = 207 ] || fail "$1: CalDAV for $USER1"
  [ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" = 200 ] \
    || fail "$1: webmail sign-in"
  [ "$(code -L "https://$HOST/admin/")" = 200 ] || fail "$1: admin panel"     # sign-in page or the setup wizard
}

echo "== 1. install $FROM"
git -C "$ROOT" worktree add --detach "$OLD" "$FROM" >/dev/null
[ -f "$OLD/docker/compose.yml" ] || { echo "$FROM has no Docker install (before v0.2): it moves to Docker by backup and restore, see docs/INSTALL.md" >&2; exit 3; }
cd "$OLD/docker"
../gencore install --yes --hostname "$HOST" --domain "$DOMAIN" || fail "install of $FROM"
wait_healthy
HASH=$("${DC[@]}" exec -T dovecot doveadm pw -s ARGON2ID -p "$PASS")
sql_q "INSERT IGNORE INTO vmail.domain (domain, transport, active, created) VALUES ('$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', 1, NOW())"
for u in $USER1 $USER2; do
  l=${u%@*}
  sql_q "INSERT INTO vmail.mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
         VALUES ('$u', '$HASH', '$l', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/${l:0:1}/${l:1:1}/${l:2:1}/$l/', 1024, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1);
         INSERT INTO vmail.forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES ('$u', '$u', '$DOMAIN', '$DOMAIN', 0, 1)"
done
sql_q "REPLACE INTO emailpanel.settings (k, v) VALUES ('upgrade_test', '$FROM')"
printf 'From: %s\r\nTo: %s\r\nSubject: before the upgrade\r\nMessage-ID: <upg-%s@upgrade.test>\r\n\r\nkeep me\r\n' "$USER1" "$USER2" "$(date +%s)" \
  | "${DC[@]}" exec -T dovecot doveadm save -u "$USER2" || fail "seed mail"
check_data "before the upgrade"
# older versions fail a backup when a file changes while it is read (fixed later): try again
for t in 1 2 3; do ../gencore backup --out "$BK" && break; [ "$t" = 3 ] && fail "backup with $FROM"; rm -f "$BK"/*; sleep 5; done
echo "installed $FROM, data added, backup made"

echo "== 2. update to $(git -C "$ROOT" rev-parse --short HEAD)"
cp "$OLD/docker/.env" "$OLD/docker/backup.passphrase" "$ROOT/docker/"
cd "$ROOT/docker"
../gencore update || fail "./gencore update"
wait_healthy 60
[ "$("${DC[@]}" ps -a --format '{{.Service}} {{.ExitCode}}' | awk '$1 == "init" {print $2}')" = 0 ] || fail "init (migrations) failed after the update"
want=$(find "$ROOT/config/sql/migrations" -name '[0-9]*.sql' | wc -l)
have=$(sql_q "SELECT COUNT(*) FROM emailpanel.schema_migrations")
[ "$have" -ge "$want" ] || fail "migrations: $have recorded, $want in this version"
check_data "after the update"
python3 - "$USER1" "$USER2" "$PASS" <<'EOF' || fail "mail after the update"
import imaplib, smtplib, ssl, sys, time
from email.message import EmailMessage
u1, u2, pw = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
m = EmailMessage(); m["From"] = u1; m["To"] = u2; m["Subject"] = "after the upgrade %d" % time.time(); m.set_content("still works")
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(u1, pw); s.send_message(m)
for _ in range(60):
    with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
        im.login(u2, pw); im.select("INBOX")
        if im.search(None, "SUBJECT", '"%s"' % m["Subject"])[1][0]:
            print("mail flows after the update"); break
    time.sleep(2)
else:
    sys.exit("not delivered within 120 s")
EOF
echo "update ok"

echo "== 3. restore drill: the $FROM backup into this version"
sql_q "REPLACE INTO emailpanel.settings (k, v) VALUES ('upgrade_test', 'changed after the backup')"
f=$(ls "$BK"/*.tar.zst.gpg)
../gencore restore "$f" --yes || fail "restore of the $FROM backup"
wait_healthy 60
check_data "after the restore"
echo "restore drill ok"
echo "UPGRADE FROM $FROM PASSED"
