#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# End-to-end test of the Docker stack (roadmap D-02), for CI or a test machine. Never on a production host:
# it publishes the mail ports and deletes its volumes at the end.
#   tools/docker-smoke.sh            build, start, test, stop and remove everything
#   KEEP=1 tools/docker-smoke.sh     leave the stack running afterwards
# Checks: services start; SMTP submission with AUTH; delivery over LMTP; IMAP; DKIM signature; HTTPS for the new and
# old webmail, the webmail API sign-in, the admin panel; CalDAV; the setup wizard (first administrator, admin networks,
# sign-in reaches two-step setup); backups from the panel (make, test) and the wizard's restore; ./gencore backup/restore.
set -euo pipefail
cd "$(dirname "$0")/../docker"
DC=(docker compose -p gencore-smoke)
DOMAIN=gencore.test HOST=mail.gencore.test USER1=alice@gencore.test USER2=bob@gencore.test
PASS=$(openssl rand -hex 12)
fail() { echo "FAIL: $*" >&2; "${DC[@]}" ps -a >&2 || true; "${DC[@]}" logs --tail 80 >&2 || true; exit 1; }
cleanup() { [ "${KEEP:-0}" = 1 ] || { docker rm -f gencore-smoke-ldap gencore-smoke-idp >/dev/null 2>&1 || true; "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; rm -f .env backup.passphrase "${J:-/nonexistent}"; rm -rf "${BK:-/nonexistent}"; }; }
trap cleanup EXIT

export GENCORE_PROJECT=gencore-smoke GENCORE_BACKUP_PASSPHRASE
GENCORE_BACKUP_PASSPHRASE=$(openssl rand -hex 24)
rm -f .env
echo "== install (./gencore install)"
! ../gencore install --yes --hostname mail.example.com >/dev/null 2>&1 || fail "install accepted the example names"
rm -f .env backup.passphrase
../gencore install --yes --clamav no --domain wrong.test || fail "gencore install"   # --domain alone: the server is mail.wrong.test
grep -q "^MAIL_HOSTNAME=mail.wrong.test$" .env && grep -q "^PRIMARY_DOMAIN=wrong.test$" .env || fail "install did not use the domain it was given"
if [ "${SMOKE_CLAMAV:-0}" = 1 ]; then   # virus scanning (optional service, needs ~1.5 GB RAM): workflow "ClamAV"
  ../gencore clamav on || fail "gencore clamav on"
  grep -q '^CLAMAV=yes$' .env && grep -q '^COMPOSE_PROFILES=clamav$' .env || fail "clamav on did not set .env"
else
  ../gencore clamav status | grep -q 'virus scanning: off' || fail "clamav status (off)"
  ! ../gencore clamav maybe >/dev/null 2>&1 || fail "clamav accepted a bad argument"
fi

# every long-running service up (and healthy where it has a check; ClamAV first downloads its signatures)
for _ in $(seq "$([ "${SMOKE_CLAMAV:-0}" = 1 ] && echo 180 || echo 90)"); do
  bad=$("${DC[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
  [ -z "$bad" ] && break
  sleep 5
done
[ -z "$bad" ] || fail "services not ready: $bad"
[ "$("${DC[@]}" ps -a --format '{{.Service}} {{.ExitCode}}' | awk '$1 == "init" {print $2}')" = 0 ] || fail "init did not finish"
echo "services ready"
echo "== set-domain (the customer typed the wrong domain at install)"
../gencore set-domain "$DOMAIN" --yes || fail "gencore set-domain"
grep -q "^MAIL_HOSTNAME=$HOST$" .env || fail "set-domain: the server name did not follow the domain"
grep -q "^PRIMARY_DOMAIN=$DOMAIN$" .env && grep -q "^MAIL_DOMAINS=$DOMAIN$" .env && grep -q "^ADMIN_EMAIL=postmaster@$DOMAIN$" .env || fail "set-domain did not update .env"
"${DC[@]}" exec -T panel grep -q "^PRIMARY_DOMAIN=$DOMAIN" /etc/gencore/site.conf || fail "set-domain: the panel still has the old domain"
"${DC[@]}" exec -T rspamd test -s "/var/lib/rspamd/dkim/$DOMAIN.dkim.key" || fail "set-domain: no DKIM key for $DOMAIN"
"${DC[@]}" exec -T web openssl x509 -in /etc/gencore/tls/fullchain.pem -noout -checkhost "$HOST" | grep -q 'does match' || fail "set-domain: the temporary certificate is still for the old name"
echo "set-domain ok"

echo "== setup wizard"
J=$(mktemp); W=(curl -sk -b "$J" -c "$J" --resolve "$HOST:443:127.0.0.1")
csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' <<<"$1" | head -1; }
TOKEN=$(grep '^SETUP_TOKEN=' .env | cut -d= -f2)
[[ "$TOKEN" =~ ^[0-9a-f]{32}$ ]] || fail "install did not create a setup code"
p=$("${W[@]}" -L "https://$HOST/admin")
grep 'Setup code' >/dev/null <<<"$p" || fail "a fresh install does not open the setup wizard"
p=$("${W[@]}" -L -d "_csrf=$(csrf "$p")&step=code&code=wrong" "https://$HOST/admin/setup.php")
grep 'not correct' >/dev/null <<<"$p" || fail "wizard accepted a wrong setup code"
p=$("${W[@]}" -L -d "_csrf=$(csrf "$p")&step=code&code=$TOKEN" "https://$HOST/admin/setup.php")
grep 'How do you want to start' >/dev/null <<<"$p" || fail "wizard: the setup code was refused"
grep -q "Set up mail for $DOMAIN" <<<"$p" || fail "wizard does not show the mail domain given at install"
! grep -q 'is not in your mail domain' <<<"$p" || fail "wizard warns although $HOST is in $DOMAIN"
grep 'Restore from a backup' >/dev/null <<<"$p" || fail "wizard: no restore choice"
ADMIN=admin@$DOMAIN APASS=$(openssl rand -hex 10)
p=$("${W[@]}" -L "https://$HOST/admin/setup.php?s=admin")
p=$("${W[@]}" -L -d "_csrf=$(csrf "$p")&step=admin&email=admin@other.org&name=Admin&password=$APASS&password2=$APASS" "https://$HOST/admin/setup.php?s=admin")
grep -q 'gencore set-domain other.org' <<<"$p" || fail "wizard: no set-domain hint for an address in another domain"
p=$("${W[@]}" -L -d "_csrf=$(csrf "$p")&step=admin&email=$ADMIN&name=Admin&password=$APASS&password2=$APASS" "https://$HOST/admin/setup.php?s=admin")
grep 'Who may open the admin panel' >/dev/null <<<"$p" || fail "wizard: administrator not created ($(grep -o 'msg err[^<]*<[^<]*' <<<"$p" | head -1))"
! ../gencore set-domain other.org --yes >/dev/null 2>&1 || fail "set-domain changed the domain after mailboxes exist"
grep -q "^PRIMARY_DOMAIN=$DOMAIN$" .env || fail "refused set-domain still changed .env"
p=$("${W[@]}" -L --data-urlencode "_csrf=$(csrf "$p")" -d step=access --data-urlencode $'nets=10.0.0.0/8\n172.16.0.0/12\n192.168.0.0/16\n127.0.0.1' "https://$HOST/admin/setup.php?s=access")
grep 'DNS records for' >/dev/null <<<"$p" || fail "wizard: admin networks not saved"
"${DC[@]}" exec -T web cat /etc/nginx/snippets/gencore-admin-allow.conf | grep 'from the setup wizard' >/dev/null || fail "wizard networks not applied in nginx"
# locked out of the panel: change the list from the server's shell
../gencore admin-allow add 198.51.100.7 >/dev/null || fail "admin-allow add"
"${DC[@]}" exec -T web grep -q 'allow 198.51.100.7/32;' /etc/nginx/snippets/gencore-admin-allow.conf || fail "admin-allow add not applied in nginx"
grep -q '^ADMIN_ALLOW=.*198.51.100.7' .env || fail "admin-allow did not update .env"
out=$(../gencore admin-allow) || fail "admin-allow list failed"
grep -q '198.51.100.7' <<<"$out" || fail "admin-allow list: $out"
! ../gencore admin-allow add not-an-ip >/dev/null 2>&1 || fail "admin-allow accepted a bad address"
../gencore admin-allow remove 198.51.100.7 >/dev/null || fail "admin-allow remove"
! "${DC[@]}" exec -T web grep -q '198.51.100.7' /etc/nginx/snippets/gencore-admin-allow.conf || fail "admin-allow remove not applied"
"${DC[@]}" exec -T web grep -q 'allow 127.0.0.1/32;' /etc/nginx/snippets/gencore-admin-allow.conf || fail "admin-allow remove dropped other entries"
echo "admin-allow ok"
# the same list in the panel: Security -> Admin access (super admin), signed in with a session made here
SID=$(openssl rand -hex 16)
printf 'admin_user|s:%d:"%s";last_active|i:%d;' "${#ADMIN}" "$ADMIN" "$(date +%s)" \
  | "${DC[@]}" exec -T panel sh -c "cat > /var/lib/php/sessions/sess_$SID && chown www-data /var/lib/php/sessions/sess_$SID"
PA=(curl -sk --resolve "$HOST:443:127.0.0.1" -b "EPSESSID=$SID")
p=$("${PA[@]}" "https://$HOST/admin/admin-access.php")
grep -q 'Allowed addresses' <<<"$p" && grep -q '127.0.0.1/32' <<<"$p" || fail "panel Admin access page: $(head -c 300 <<<"$p")"
grep -q 'admin-access.php' <<<"$p" || fail "Admin access is not in the menu"
p=$("${PA[@]}" -L --data-urlencode "_csrf=$(csrf "$p")" -d action=save --data-urlencode "nets=203.0.113.9" "https://$HOST/admin/admin-access.php")
grep -q 'locked out' <<<"$p" || fail "Admin access saved a list without the admin's own address"
"${DC[@]}" exec -T web grep -q 'allow 203.0.113.9' /etc/nginx/snippets/gencore-admin-allow.conf && fail "the refused list was applied"
p=$("${PA[@]}" -L --data-urlencode "_csrf=$(csrf "$p")" -d action=save --data-urlencode $'nets=10.0.0.0/8\n172.16.0.0/12\n192.168.0.0/16\n127.0.0.1\n203.0.113.9' "https://$HOST/admin/admin-access.php")
grep -q 'Saved and applied' <<<"$p" || fail "Admin access: save failed"
"${DC[@]}" exec -T web grep -q 'allow 203.0.113.9/32;' /etc/nginx/snippets/gencore-admin-allow.conf || fail "Admin access: not applied in nginx"
p=$("${PA[@]}" -L --data-urlencode "_csrf=$(csrf "$p")" -d action=remove -d net=203.0.113.9/32 "https://$HOST/admin/admin-access.php")
! "${DC[@]}" exec -T web grep -q '203.0.113.9' /etc/nginx/snippets/gencore-admin-allow.conf || fail "Admin access: remove not applied"
p=$("${PA[@]}" -L --data-urlencode "_csrf=$(csrf "$p")" -d action=save --data-urlencode "nets=not-an-ip" "https://$HOST/admin/admin-access.php")
grep -q 'Not an IP address' <<<"$p" || fail "Admin access accepted a bad address"
[ "$("${DC[@]}" exec -T mariadb sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD mariadb -u root -N -B emailpanel -e "SELECT COUNT(*) FROM audit_log WHERE action = \"admin-allow\""' | tr -d '\r')" -ge 2 ] || fail "Admin access changes are not in the audit log"
out=$(../gencore dns) || fail "gencore dns"
grep -q "dkim._domainkey.$DOMAIN.*v=DKIM1" <<<"$out" && grep -q "_dmarc.$DOMAIN" <<<"$out" || fail "gencore dns: $out"
echo "panel admin access, dns ok"
echo "== dashboard health and branding (the customer's name, not ours)"
# the indexer skips a run while another holds its lock (the controller's cron runs it too): wait for the health row
for _ in $(seq 30); do
  "${DC[@]}" exec -T controller email-panel-indexer >/dev/null 2>&1 || fail "email-panel-indexer failed in the controller"
  hv=$("${DC[@]}" exec -T mariadb sh -c 'MYSQL_PWD=$MARIADB_ROOT_PASSWORD mariadb -u root -N -B emailpanel -e "SELECT v FROM metrics WHERE k = \"health\""' | tr -d '\r')
  python3 -c 'import json,sys; s=json.loads(sys.argv[1])["services"]; sys.exit(0 if len(s) >= 8 and all(v == "active" for v in s.values()) else 1)' "$hv" 2>/dev/null && break
  sleep 4
done
python3 -c 'import json,sys; s=json.loads(sys.argv[1])["services"]; sys.exit(0 if len(s) >= 8 and all(v == "active" for v in s.values()) else 1)' "$hv" \
  || fail "dashboard health: services not all reported active: $hv"
if [ "${SMOKE_CLAMAV:-0}" != 1 ]; then   # switched-off virus scanning: listed as off (grey chip), not as down
  python3 -c 'import json,sys; sys.exit(0 if "clamav-daemon" in json.loads(sys.argv[1]).get("off", []) else 1)' "$hv" || fail "health does not list ClamAV as off: $hv"
fi
p=$("${PA[@]}" "https://$HOST/admin/dashboard.php")
grep -q '<span class="chip"><span class="dot ">' <<<"$p" || fail "dashboard shows no service chips"
grep -q '</span>Webmail</span>' <<<"$p" && ! grep -qE 'zcom-mail|php8\.4-fpm|redis-server' <<<"$p" || fail "dashboard shows process names instead of what the services do"
grep -q "$DOMAIN Admin" <<<"$p" || fail "panel is not named after $DOMAIN"
grep -q 'Powered by GenCore Mail' <<<"$p" || fail "super admin footer"
[ "${SMOKE_CLAMAV:-0}" = 1 ] || grep -q 'Virus scanning · off' <<<"$p" || fail "dashboard does not show virus scanning as off"
p=$(curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/admin/login.php")
grep -q "$DOMAIN Admin" <<<"$p" || fail "panel sign-in page is not named after $DOMAIN"
! grep -qi 'gencore' <<<"$(sed 's/<[^>]*>//g' <<<"$p" | sed "s/$DOMAIN//g")" || fail "panel sign-in page shows our name: $(grep -oi '.\{30\}gencore.\{30\}' <<<"$p" | head -2)"
b=$(curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/app/api/brand")
python3 -c 'import json,sys; b=json.loads(sys.argv[1]); d=sys.argv[2]; sys.exit(0 if b["app"] == d + " Mail" and b["org"] == d else 1)' "$b" "$DOMAIN" || fail "webmail brand is not the domain: $b"
for m in /app/manifest.webmanifest /app/manifest.json; do
  curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST$m" | grep -q "\"name\": \"$DOMAIN Mail\"" || fail "installed-app name in $m"
done
p=$(curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/help")
grep -q 'data-brand="host"' <<<"$p" && ! grep -qi 'azzmedical\|gencore' <<<"$(sed "s/$DOMAIN//g" <<<"$p")" || fail "help page has someone else's names"
curl -sk --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$HOST/app/brand-pages.js" | grep -q 200 || fail "brand-pages.js missing"
echo "health and branding ok"
p=$("${W[@]}" -L "https://$HOST/admin/setup.php?s=https")
grep 'self-signed' >/dev/null <<<"$p" || fail "wizard: certificate step"
grep -q 'already has a valid certificate' <<<"$p" && fail "wizard calls the temporary certificate valid"
p=$("${W[@]}" -L "https://$HOST/admin/setup.php?s=finish")
p=$("${W[@]}" -L -d "_csrf=$(csrf "$p")&step=finish" "https://$HOST/admin/setup.php")
p=$("${W[@]}" -L -d "step=password&email=$ADMIN&password=$APASS" "https://$HOST/admin/login.php")
grep 'Set up two-step sign-in' >/dev/null <<<"$p" || fail "the new administrator cannot sign in"
p=$(curl -sk --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{redirect_url}' "https://$HOST/admin/setup.php")
[[ "$p" == */admin/login.php ]] || fail "the setup wizard is still open after Finish ($p)"
echo "wizard ok"

echo "== mailboxes"
HASH=$("${DC[@]}" exec -T dovecot doveadm pw -s ARGON2ID -p "$PASS")
ROOTPW=$(grep '^DB_ROOT_PASSWORD=' .env | cut -d= -f2)
sql() { "${DC[@]}" exec -T -e MYSQL_PWD="$ROOTPW" mariadb mariadb -u root vmail -e "$1"; }
sql_q() { "${DC[@]}" exec -T -e MYSQL_PWD="$ROOTPW" mariadb mariadb -u root -N -B -e "$1"; }
# panel -> controller helper call, JSON out
ctl() { "${DC[@]}" exec -T panel php -r 'require "/opt/www/email-admin/controller-lib.php"; echo json_encode(controller_json($argv[1], array_slice($argv, 2)));' -- "$@"; }
sql "INSERT IGNORE INTO domain (domain, transport, active, created) VALUES ('$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', 1, NOW())"
for u in $USER1 $USER2; do
  l=${u%@*}
  sql "INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
       VALUES ('$u', '$HASH', '$l', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/${l:0:1}/${l:1:1}/${l:2:1}/$l/', 1024, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1)"
  # the self-forwarding row the panel writes for every mailbox (alias domains resolve through it)
  sql "INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES ('$u', '$u', '$DOMAIN', '$DOMAIN', 0, 1)"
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
# send as a group address (M-07): allowed member may use it as sender, others are refused by Postfix
sql_q "INSERT IGNORE INTO vmail.alias (address, name, domain, active) VALUES ('info@$DOMAIN', 'Info', '$DOMAIN', 1);
  INSERT IGNORE INTO vmail.send_as (address, member) VALUES ('info@$DOMAIN', '$USER1')" >/dev/null
python3 - "$USER1" "$USER2" "$PASS" "info@$DOMAIN" <<'EOF2' || fail "send-as a group address"
import smtplib, ssl, sys
u1, u2, pw, al = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
def send(user):
    with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
        s.starttls(context=ctx); s.login(user, pw)
        s.sendmail(al, [u2], "From: %s\r\nTo: %s\r\nSubject: send-as\r\n\r\nhello\r\n" % (al, u2))
send(u1)
try:
    send(u2); sys.exit("an unauthorised mailbox could send as the group address")
except smtplib.SMTPRecipientsRefused:
    pass
except smtplib.SMTPSenderRefused:
    pass
EOF2
echo "send-as ok"

# spam learning (M-13): COPY into Junk -> learned as spam, out of Junk -> ham (imapsieve -> gencore-learn -> Rspamd)
learned() { "${DC[@]}" exec -T rspamd rspamc stat | sed -n "s/.*BAYES_$1 .*learned: \([0-9]*\);.*/\1/p"; }
spam0=$(learned SPAM) ham0=$(learned HAM)
python3 - "$USER2" "$PASS" <<'EOF2' || fail "junk moves over IMAP"
import imaplib, ssl, sys, time
u, pw = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
words = " ".join("cheap pills offer winner lottery prize claim urgent account verify bank transfer %d" % i for i in range(30))
def msg(n, body):
    return ("From: offers@spam.example\r\nTo: %s\r\nSubject: learn %s\r\nMessage-ID: <learn%s-%d@spam.example>\r\n\r\n%s\r\n" % (u, n, n, time.time(), body)).encode()
with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
    im.login(u, pw); im.create("Junk")
    # whole words in the subjects: the full-text index (S-02) ignores one-letter terms
    im.append("INBOX", None, None, msg("alpha", words)); im.append("INBOX", None, None, msg("bravo", words.replace("cheap", "meeting agenda minutes")))
    im.select("INBOX"); uids = im.uid("SEARCH", None, "ALL")[1][0].split()[-2:]
    assert im.uid("COPY", b",".join(uids), "Junk")[0] == "OK"       # both learned as spam
    im.select("Junk"); found = im.uid("SEARCH", None, "SUBJECT", "bravo")[1][0].split()
    assert found, "SUBJECT search in Junk found nothing; Junk has %r" % (im.uid("SEARCH", None, "ALL")[1],)
    juid = found[-1]
    assert im.uid("COPY", juid, "INBOX")[0] == "OK"                 # b: relearned as ham
EOF2
for _ in $(seq 20); do [ "$(learned SPAM)" -gt "$spam0" ] && [ "$(learned HAM)" -gt "$ham0" ] && break; sleep 2; done
[ "$(learned SPAM)" -gt "$spam0" ] && [ "$(learned HAM)" -gt "$ham0" ] || fail "Rspamd did not learn from Junk moves (spam $spam0 -> $(learned SPAM), ham $ham0 -> $(learned HAM)); $("${DC[@]}" logs --tail 30 dovecot 2>&1 | grep -i 'learn\|sieve' | tail -5)"
echo "spam learning ok"

echo "== web"
code() { curl -sk -o /dev/null -w '%{http_code}' --resolve "$HOST:443:127.0.0.1" "$@"; }
[ "$(code "https://$HOST/app/")" = 200 ] || fail "webmail"
p=$(curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/app/")
grep -q 'src="/app/assets/index-' <<<"$p" && ! grep -q 'zmail\|app-next' <<<"$p" || fail "/app/ is not the GenCore webmail"
[ "$(curl -sk --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{http_code} %{redirect_url}' "https://$HOST/app-next/settings")" = "301 https://$HOST/app/settings" ] \
  || fail "the earlier /app-next/ address does not lead to /app/"
[ "$(code "https://$HOST/app/z.png")" != 200 ] || fail "files of the previous webmail are still served"
[ "$(code -L "https://$HOST/admin")" = 200 ] || fail "admin panel"
page=$(curl -skL --resolve "$HOST:443:127.0.0.1" "https://$HOST/admin")      # not piped into grep -q: SIGPIPE + pipefail
grep -qi "<form" <<<"$page" || fail "admin sign-in form"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" = 200 ] || fail "webmail sign-in"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"wrong-$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" != 200 ] || fail "wrong password accepted"
# password policy (M-05): the webmail follows the panel's rules
WJ=$(mktemp)
for _ in $(seq 8); do   # sign-ins are rate limited (nginx, 10 a minute): the two above may use up the burst
  lc=$(curl -sk -c "$WJ" --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{http_code}' -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' \
    -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")
  [ "$lc" = 200 ] && break; sleep 8
done
[ "$lc" = 200 ] || fail "webmail sign-in for the password policy: HTTP $lc"
sql_q "REPLACE INTO emailpanel.settings (k, v) VALUES ('pw_min_length', '20')" >/dev/null
pp=$(curl -sk -b "$WJ" --resolve "$HOST:443:127.0.0.1" "https://$HOST/app/api/password-policy")
grep '"min":20' >/dev/null <<<"$pp" || fail "webmail ignores the password policy: $pp"
r=$(curl -sk -b "$WJ" --resolve "$HOST:443:127.0.0.1" -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' \
  -d "{\"email\":\"$USER1\",\"current\":\"$PASS\",\"new\":\"Short-Pass-9\"}" "https://$HOST/app/api/password")
grep 'at least 20' >/dev/null <<<"$r" || fail "webmail accepted a password shorter than the policy: $r"
sql_q "DELETE FROM emailpanel.settings WHERE k = 'pw_min_length'" >/dev/null
# app passwords (M-04): made in the webmail, work for IMAP, refused for the webmail sign-in, gone once removed
wj() { curl -sk -b "$WJ" --resolve "$HOST:443:127.0.0.1" -H 'X-ZM: 1' -H 'Content-Type: application/json' "$@"; }
r=$(wj -X POST -d '{"name":"CI phone"}' "https://$HOST/app/api/a/$USER1/app-passwords")
APW=$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["password"])' "$r" 2>/dev/null) || fail "app password not made: $r"
imap_ok() { python3 - "$USER1" "$1" <<'EOF2'
import imaplib, ssl, sys
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
try:
    with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
        im.login(sys.argv[1], sys.argv[2])
except imaplib.IMAP4.error:
    sys.exit(1)
EOF2
}
imap_ok "$APW" || fail "IMAP login with an app password"
imap_ok "x$APW" && fail "IMAP accepted a wrong app password"
code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$APW\",\"remember\":false}" "https://$HOST/app/api/login" | grep -x 401 >/dev/null \
  || fail "the webmail sign-in accepted an app password"
id=$(wj "https://$HOST/app/api/a/$USER1/app-passwords" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
wj -X DELETE "https://$HOST/app/api/a/$USER1/app-passwords/$id" >/dev/null
imap_ok "$APW" && fail "a removed app password still works"
echo "app passwords ok"
# labels, search operators, rules on existing mail (W-11): IMAP keywords + a label setting, label: search, rule apply
python3 - "$USER1" "$PASS" <<'EOF2' || fail "could not put test mail in the inbox"
import imaplib, ssl, sys, time
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
    im.login(sys.argv[1], sys.argv[2])
    for frm, subj in (("billing@vendor.test", "Invoice 77"), ("shop@store.test", "Receipt 88")):
        im.append("INBOX", None, imaplib.Time2Internaldate(time.time()),
                  ("From: %s\r\nTo: %s\r\nSubject: %s\r\nMessage-ID: <%s@ci>\r\n\r\nhello\r\n" % (frm, sys.argv[1], subj, subj.replace(" ", ""))).encode())
EOF2
LBL=gc-0a1b2c3d
# the label list is a user setting (PUT /settings takes the whole object: keep the rest)
st=$(wj "https://$HOST/app/api/me" | python3 -c 'import json,sys; s=json.load(sys.stdin)["settings"]; s["labels"]=[{"id":"'$LBL'","name":"Paid bills","color":"#188038"}]; print(json.dumps({"settings":s}))')
wj -X PUT -d "$st" -o /dev/null "https://$HOST/app/api/settings"
uid_of() { wj "https://$HOST/app/api/a/$USER1/search?q=$(python3 -c 'import urllib.parse,sys; print(urllib.parse.quote(sys.argv[1]))' "$1")" \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(" ".join(str(i["uid"]) for i in d["items"]))'; }
U77=$(uid_of "subject:\"Invoice 77\"")
[ -n "$U77" ] && [ "$(wc -w <<<"$U77")" = 1 ] || fail "search subject: found '$U77'"
[ "$(uid_of 'from:billing@vendor.test')" = "$U77" ] || fail "search from: operator"
[ -z "$(uid_of 'from:billing@vendor.test has:attachment')" ] || fail "search has:attachment matched a plain message"
[ -z "$(uid_of 'from:billing@vendor.test before:2001-01-01')" ] || fail "search before: matched new mail"
[ "$(uid_of 'from:billing@vendor.test after:2001-01-01 is:unread')" = "$U77" ] || fail "search after:/is:unread"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -b "$WJ" -d "{\"folder\":\"INBOX\",\"uids\":[$U77],\"addLabels\":[\"\\\\Deleted\"]}" "https://$HOST/app/api/a/$USER1/flags")" = 400 ] \
  || fail "flags accepted a system flag as a label"
wj -X POST -o /dev/null -d "{\"folder\":\"INBOX\",\"uids\":[$U77],\"addLabels\":[\"$LBL\"]}" "https://$HOST/app/api/a/$USER1/flags"
r=$(wj "https://$HOST/app/api/a/$USER1/messages?folder=INBOX&threads=1")
python3 -c 'import json,sys; d=json.loads(sys.argv[1]); it=[i for i in d["items"] if i["subject"]=="Invoice 77"][0]; sys.exit(0 if it.get("labels")==[sys.argv[2]] else 1)' "$r" "$LBL" \
  || fail "the list does not show the label"
[ "$(uid_of 'label:"Paid bills"')" = "$U77" ] || fail "search label:Name (by name) did not find the labelled message"
[ -z "$(uid_of 'label:nosuchlabel')" ] || fail "an unknown label matched mail"
# a rule that labels + marks read; compiled to Sieve keywords; "run now" on the Inbox labels the old Receipt mail
r=$(wj -X PUT -d "{\"rules\":[{\"id\":\"ci-rule\",\"name\":\"Receipts\",\"on\":true,\"match\":\"any\",\"stop\":false,\"conditions\":{\"from\":[],\"to\":[],\"subject\":[\"Receipt\"],\"body\":[],\"attachment\":false},\"actions\":{\"moveTo\":null,\"markRead\":true,\"flag\":false,\"forwardTo\":[],\"delete\":false,\"labels\":[\"$LBL\",\"bogus\"]}}],\"autoreply\":{},\"blocked\":[]}" \
  "https://$HOST/app/api/a/$USER1/sieve")
grep -F "\"labels\": [\"$LBL\"]" >/dev/null <<<"$r" || grep -F "\"labels\":[\"$LBL\"]" >/dev/null <<<"$r" || fail "rule label action not kept (or bogus kept): ${r:0:300}"
r=$(wj -X POST -d '{"id":"ci-rule"}' "https://$HOST/app/api/a/$USER1/sieve/apply")
python3 -c 'import json,sys; sys.exit(0 if json.loads(sys.argv[1])["count"]>=1 else 1)' "$r" || fail "run rule now: $r"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -b "$WJ" -d '{"id":"nope"}' "https://$HOST/app/api/a/$USER1/sieve/apply")" = 404 ] || fail "apply of an unknown rule"
[ "$(wc -w <<<"$(uid_of 'label:"Paid bills"')")" = 2 ] || fail "run rule now did not label the old Receipt message"
[ -n "$(uid_of 'subject:"Receipt 88" is:read')" ] || fail "run rule now did not mark it read"
# new mail through the rule gets the label on delivery (Sieve)
python3 - "$USER1" "$PASS" <<'EOF2' || fail "could not send through submission"
import smtplib, ssl, sys
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(sys.argv[1], sys.argv[2])
    s.sendmail(sys.argv[1], [sys.argv[1]], "From: %s\r\nTo: %s\r\nSubject: Receipt 99\r\n\r\nnew\r\n" % (sys.argv[1], sys.argv[1]))
EOF2
for _ in $(seq 1 30); do [ -n "$(uid_of 'subject:"Receipt 99"')" ] && break; sleep 1; done
[ -n "$(uid_of 'subject:"Receipt 99" label:"Paid bills"')" ] || fail "a rule did not label new mail on delivery"
# clean up: no rules, no labels, test messages gone
wj -X PUT -o /dev/null -d '{"rules":[],"autoreply":{},"blocked":[]}' "https://$HOST/app/api/a/$USER1/sieve"
st=$(wj "https://$HOST/app/api/me" | python3 -c 'import json,sys; s=json.load(sys.stdin)["settings"]; s.pop("labels",None); print(json.dumps({"settings":s}))')
wj -X PUT -d "$st" -o /dev/null "https://$HOST/app/api/settings"
python3 - "$USER1" "$PASS" <<'EOF2'
import imaplib, ssl, sys
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx) as im:
    im.login(sys.argv[1], sys.argv[2]); im.select("INBOX")
    for q in ('SUBJECT "Invoice 77"', 'SUBJECT "Receipt 88"', 'SUBJECT "Receipt 99"'):
        typ, d = im.uid("SEARCH", None, q)
        for u in d[0].split():
            im.uid("STORE", u, "+FLAGS", r"(\Deleted)")
    im.expunge()
EOF2
echo "labels, search operators and rules on existing mail ok"
# the checks above failed sign-ins on purpose; the lockout (5 per mailbox in 15 minutes) must not stop the next ones
sql_q "DELETE FROM zcommail.login_attempts WHERE ok = 0" >/dev/null
# two-step sign-in (M-04): turn on with a TOTP code, sign-in then needs a code (recovery codes work once), turn off
r=$(wj -X POST "https://$HOST/app/api/a/$USER1/2fa/start")
grep -F '<svg' >/dev/null <<<"$r" || fail "2FA setup has no QR code: ${r:0:200}"
SECRET=$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["secret"].replace(" ", ""))' "$r")
totp() { python3 -c 'import base64,hmac,hashlib,struct,sys,time
k=base64.b32decode(sys.argv[1]+"="*(-len(sys.argv[1])%8)); h=hmac.new(k,struct.pack(">Q",int(time.time())//30),hashlib.sha1).digest(); o=h[19]&15
print("%06d"%((struct.unpack(">I",h[o:o+4])[0]&0x7fffffff)%1000000))' "$1"; }
r=$(wj -X POST -d "{\"code\":\"$(totp "$SECRET")\"}" "https://$HOST/app/api/a/$USER1/2fa/confirm")
mapfile -t REC < <(python3 -c 'import json,sys; print("\n".join(json.loads(sys.argv[1])["recovery"]))' "$r" 2>/dev/null) || true
[ ${#REC[@]} -eq 10 ] || fail "2FA not turned on: $r"
login() {   # sign-in status code; waits out nginx's sign-in rate limit (10/min, burst 5)
  local c; for _ in 1 2 3 4 5 6; do
    c=$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"code\":\"$1\"}" "https://$HOST/app/api/login")
    [ "$c" = 429 ] || break; sleep 7
  done; echo "$c"; }
[ "$(login '')" = 428 ] || fail "sign-in without the code was not stopped"
[ "$(login 000000)" = 401 ] || fail "a wrong code was accepted"
[ "$(login "${REC[0]}")" = 200 ] || fail "a recovery code did not work"
[ "$(login "${REC[0]}")" = 401 ] || fail "a recovery code worked twice"
r=$(wj -X POST -d "{\"code\":\"${REC[1]}\"}" "https://$HOST/app/api/a/$USER1/2fa/disable"); grep '"ok":true' >/dev/null <<<"$r" || fail "2FA not turned off: $r"
[ "$(login '')" = 200 ] || fail "sign-in still asks for a code after turning 2FA off"
echo "two-step sign-in ok"
rm -f "$WJ"
dav=$(code -u "$USER1:$PASS" -X PROPFIND -H 'Depth: 0' "https://$HOST/dav/$USER1/")
[ "$dav" = 207 ] || fail "CalDAV (HTTP $dav)"
# client auto-setup (M-10): Thunderbird autoconfig (HTTP and HTTPS), Outlook autodiscover, Apple profile
W="https://$HOST"; wcurl() { curl -sk --resolve "$HOST:443:127.0.0.1" "$@"; }
r=$(curl -s -H "Host: autoconfig.$DOMAIN" "http://127.0.0.1/mail/config-v1.1.xml?emailaddress=$USER1"); grep -F "<hostname>$HOST</hostname>" >/dev/null <<<"$r" || fail "autoconfig over HTTP: $r"
r=$(wcurl "$W/.well-known/autoconfig/mail/config-v1.1.xml"); grep -F '<port>993</port>' >/dev/null <<<"$r" || fail "autoconfig over HTTPS: $r"
r=$(wcurl -X POST --data "<Autodiscover><Request><EMailAddress>$USER1</EMailAddress></Request></Autodiscover>" "$W/Autodiscover/Autodiscover.xml")
grep -F "<LoginName>$USER1</LoginName>" >/dev/null <<<"$r" || fail "autodiscover: $r"
r=$(wcurl "$W/app/api/mobileconfig?email=$USER1"); grep -F 'com.apple.mail.managed' >/dev/null <<<"$r" || fail "apple profile"
echo "web ok"

echo "== controller, scheduled jobs, logs"
# panel -> controller (HMAC socket) -> postqueue in the postfix container
q=$("${DC[@]}" exec -T panel php -r 'require "/opt/www/email-admin/controller-lib.php"; echo json_encode(controller_json("tool", ["queue"]));')
echo "$q" | grep '"ok":true' >/dev/null || fail "controller queue call: $q"
"${DC[@]}" exec -T panel php -r 'require "/opt/www/email-admin/controller-lib.php"; echo json_encode(controller_call("nope", []));' | grep error >/dev/null || fail "controller accepted an unknown helper"
"${DC[@]}" exec -T controller grep -q "postfix/smtpd" /var/log/mail.log || fail "mail.log on the shared volume"
"${DC[@]}" exec -T controller grep -q "imap-login" /var/log/dovecot/imap.log || fail "dovecot imap.log on the shared volume"
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; email-panel-indexer && email-panel-alerts' || fail "indexer/alerts run"
# the Mail Log index must hold the mail sent above (rsyslog may write RFC 3339 stamps), and the trace must find its lines
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; email-panel-indexer --backfill' >/dev/null || fail "indexer backfill"
TQ=$(sql_q "SELECT CONCAT(qid, ' ', ts) FROM emailpanel.mx_q ORDER BY ts DESC LIMIT 1")
[ -n "$TQ" ] || fail "Mail Log index is empty after mail was sent: $("${DC[@]}" exec -T controller head -c 300 /var/log/mail.log)"
ctl trace show ${TQ% *} ${TQ#* } | grep -q "${TQ% *}:" || fail "trace found no log lines for ${TQ% *}"
echo "mail log index + trace ok"
ctl logs list | grep -q '"key":"mail"' || fail "log viewer: mail.log not listed: $(ctl logs list | head -c 300)"
ctl logs tail mail 20 postfix | grep -q 'postfix' || fail "log viewer: tail"
ctl logs tail ../../etc/shadow 5 | grep -q '"ok":false' || fail "log viewer read a file outside its list"
echo "logs ok"
# encrypted delivery to chosen domains (I-06): the Postfix TLS policy map answers from vmail.tls_policy
sql_q "INSERT INTO vmail.tls_policy (domain, policy) VALUES ('partner.test', 'verify'), ('lab.test', 'encrypt')" >/dev/null
[ "$("${DC[@]}" exec -T postfix postmap -q partner.test mysql:/etc/postfix/mysql/tls_policy.cf)" = "verify match=hostname:nexthop" ] || fail "TLS policy map (verify)"
[ "$("${DC[@]}" exec -T postfix postmap -q lab.test mysql:/etc/postfix/mysql/tls_policy.cf)" = "encrypt" ] || fail "TLS policy map (encrypt)"
"${DC[@]}" exec -T postfix postconf -h smtp_tls_policy_maps | grep -q tls_policy.cf || fail "smtp_tls_policy_maps not set"
sql_q "DELETE FROM vmail.tls_policy" >/dev/null
echo "tls policy ok"
"${DC[@]}" exec -T rspamd grep -q '@\.' /var/lib/gencore/maps/gencore_limits.map || fail "rate-limit map not written"
"${DC[@]}" exec -T controller systemctl is-active postfix dovecot nginx mariadb >/dev/null || fail "service states"
# allow & block lists (M-02): panel table -> sync -> map -> Rspamd plugin gencore_lists
sql_q "INSERT INTO emailpanel.sender_lists (owner, kind, pattern) VALUES ('@.', 'block', 'evil@spam.test'), ('$USER1', 'allow', '@friend.test')" >/dev/null
sync_maps() { "${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT GENCORE_LIMITS_MAP=/var/lib/gencore/maps/gencore_limits.map GENCORE_REDIS_HOST=redis; gencore-ratelimit-sync'; }
sync_maps || fail "sync with lists"
"${DC[@]}" exec -T rspamd grep 'evil@spam.test' /var/lib/gencore/maps/gencore_lists.map >/dev/null || fail "lists map not written"
scan() { printf 'From: %s\r\nTo: %s\r\nSubject: list test\r\nMessage-ID: <%s@test>\r\n\r\nhello\r\n' "$1" "$2" "$RANDOM" \
  | "${DC[@]}" exec -T rspamd rspamc --from "$1" --rcpt "$2" --ip 198.51.100.7 --helo mx.example.net; }
for _ in $(seq 30); do r=$(scan evil@spam.test "$USER2"); grep GENCORE_BLOCKLIST >/dev/null <<<"$r" && break; sleep 5; done
grep 'Action: reject' >/dev/null <<<"$r" && grep GENCORE_BLOCKLIST >/dev/null <<<"$r" || fail "block list not applied: $(grep -E 'Action|GENCORE' <<<"$r"); rspamd: $("${DC[@]}" logs rspamd 2>&1 | grep -i 'gencore_lists\|rereading' | tail -5)"
r=$(scan friend@friend.test "$USER1"); grep GENCORE_ALLOWLIST >/dev/null <<<"$r" || fail "allow list not applied: $r"
# Office macro scanning (M-12): olefy answers, an auto-running macro that starts a shell scores OLETOOLS
python3 - <<'EOF2' | "${DC[@]}" exec -T rspamd python3 -c 'import socket,sys; d=sys.stdin.buffer.read(); s=socket.create_connection(("olefy",10055),timeout=30); s.sendall(b"OLEFY/1.0\nMethod: oletools\nRspamd-ID: smoke\n\n"+d); s.shutdown(socket.SHUT_WR); r=b"".join(iter(lambda: s.recv(8192), b"")); print(r.decode()); sys.exit(0 if r.endswith(b"\t\n\n\t") and b"AutoExec" in r else 1)' || fail "olefy did not report the auto-run macro"
import sys
sys.stdout.write("Attribute VB_Name = \"Module1\"\nSub AutoOpen()\n  Dim x\n  x = Shell(\"cmd.exe /c powershell -enc AAAA\", vbHide)\nEnd Sub\n")
EOF2
ole_mail() { python3 - "$1" "$2" <<'EOF2'
import sys
from email.message import EmailMessage
m = EmailMessage(); m["From"], m["To"], m["Subject"] = sys.argv[1], sys.argv[2], "invoice"
m.set_content("see attached")
vba = b"Attribute VB_Name = \"Module1\"\nSub AutoOpen()\n  Dim x\n  x = Shell(\"cmd.exe /c powershell -enc AAAA\", vbHide)\nEnd Sub\n" + b"' padding: Rspamd skips parts under 500 bytes\n" * 20
m.add_attachment(vba, maintype="application", subtype="msword", filename="invoice.doc")
sys.stdout.write(m.as_string())
EOF2
}
r=$(ole_mail bad@macro.test "$USER2" | "${DC[@]}" exec -T rspamd rspamc --from bad@macro.test --rcpt "$USER2" --ip 198.51.100.9 --helo mx.example.net)
grep -q "OLETOOLS" <<<"$r" || fail "macro mail not flagged: $(grep -E 'Action|OLETOOLS' <<<"$r"); rspamd: $("${DC[@]}" logs rspamd 2>&1 | grep -i oletools | tail -5)"
echo "olefy ok"
r=$(scan friend@friend.test "$USER2"); grep 'GENCORE_' >/dev/null <<<"$r" && fail "alice's allow list applied to bob: $r"
sync_maps; [ "$(sql_q "SELECT hits FROM emailpanel.sender_lists WHERE pattern = 'evil@spam.test'")" -ge 1 ] || fail "list hits not counted"
sql_q "DELETE FROM emailpanel.sender_lists" >/dev/null
# spam thresholds (M-03): a mailbox's own refuse score reaches Rspamd (shown as "Score: x / <reject>"); others keep the default
sql_q "INSERT INTO emailpanel.spam_settings (owner, junk_score, reject_score) VALUES ('$USER2', 30.0, 42.0)" >/dev/null
sync_maps || fail "sync with spam settings"
for _ in $(seq 30); do r=$(scan friend@friend.test "$USER2"); grep -E 'Score: .* / 42' >/dev/null <<<"$r" && break; sleep 5; done
grep -E 'Score: .* / 42' >/dev/null <<<"$r" || fail "per-mailbox spam threshold not applied: $(grep Score <<<"$r")"
r=$(scan friend@friend.test "$USER1"); grep -E 'Score: .* / 42' >/dev/null <<<"$r" && fail "bob's threshold applied to alice"
sql_q "DELETE FROM emailpanel.spam_settings" >/dev/null; sync_maps
ctl spam stat | grep '"ok": *true' >/dev/null || fail "spam stat: $(ctl spam stat)"
"${DC[@]}" exec -T controller rclone version >/dev/null || fail "rclone missing in the controller (off-site backups)"
"${DC[@]}" exec -T controller gencore-watchdog run || fail "watchdog: a probe failed on a healthy stack"
ctl watchdog status | grep -q '"imap": *{"ok": *true' || fail "watchdog status: $(ctl watchdog status)"
# notices (M-14): a mailbox over 90% gets the quota notice in its inbox; branding overrides /brand
sql_q "UPDATE vmail.mailbox SET quota = 1 WHERE username = '$USER2';
  REPLACE INTO vmail.used_quota (username, bytes, messages) VALUES ('$USER2', 1000000, 1);
  REPLACE INTO emailpanel.branding (k, v) VALUES ('app_name', 'Smoke Mail'), ('color', '#7a1fa2')" >/dev/null
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; gencore-quota-notify run' || fail "quota notify run"
"${DC[@]}" exec -T dovecot doveadm search -u "$USER2" mailbox INBOX subject "full" | grep -q . || fail "quota notice not delivered"
"${DC[@]}" exec -T dovecot doveadm fetch -u "$USER2" hdr.from mailbox INBOX subject "full" | grep -q "Smoke Mail" || fail "quota notice not sent with the brand name"
[ "$(sql_q "SELECT level FROM emailpanel.quota_notice WHERE username = '$USER2'")" = 95 ] || fail "quota notice level not recorded"
sleep 31   # /brand caches for 30 s
curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/app/api/brand" | grep -q '"color": *"#7a1fa2"' || fail "branding not in /brand: $(curl -sk --resolve "$HOST:443:127.0.0.1" "https://$HOST/app/api/brand")"
sql_q "UPDATE vmail.mailbox SET quota = 0 WHERE username = '$USER2'; DELETE FROM emailpanel.branding" >/dev/null
echo "notices ok"
# MTA-STS policy (M-11) on any host name of the server, and the certificate-name job
curl -sk --resolve "mta-sts.$DOMAIN:443:127.0.0.1" "https://mta-sts.$DOMAIN/.well-known/mta-sts.txt" | grep -q "^mx: $HOST" || fail "MTA-STS policy: $(curl -sk --resolve "mta-sts.$DOMAIN:443:127.0.0.1" "https://mta-sts.$DOMAIN/.well-known/mta-sts.txt")"
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; gencore-acme-names' || fail "acme-names run"
# own DNSSEC resolver (M-11): validates, and Postfix uses DANE
"${DC[@]}" exec -T unbound dig +dnssec +time=5 +tries=2 @127.0.0.1 isc.org SOA | grep -q "flags:.* ad" || fail "unbound does not validate DNSSEC: $("${DC[@]}" exec -T unbound dig +dnssec @127.0.0.1 isc.org SOA | grep flags)"
"${DC[@]}" exec -T unbound dig +time=5 @127.0.0.1 dnssec-failed.org A | grep -q "status: SERVFAIL" || fail "unbound accepts a broken DNSSEC signature"
[ "$("${DC[@]}" exec -T postfix postconf -h smtp_tls_security_level | tr -d '\r')" = dane ] || fail "postfix outbound TLS is not DANE"
"${DC[@]}" exec -T postfix grep -q trust-ad /etc/resolv.conf || fail "postfix resolv.conf lacks trust-ad"
echo "dns ok"
# data protection (v0.4): a monitor rule records a card number sent outside, a block rule refuses patient data
sql_q "INSERT INTO emailpanel.dlp_rules (name, mode, direction, scope, external_only, match_any, detectors, created) VALUES
  ('smoke cards', 'monitor', 'out', '*', 1, 1, '[{\"t\":\"card\",\"n\":1}]', UNIX_TIMESTAMP()),
  ('smoke patients', 'block', 'out', '*', 1, 0, '[{\"t\":\"words\",\"n\":1,\"w\":[\"diagnosis\"]},{\"t\":\"cnic\",\"n\":1}]', UNIX_TIMESTAMP())" >/dev/null
sync_maps
dscan() { printf 'From: %s\r\nTo: x@outside.test\r\nSubject: dlp\r\n\r\n%s\r\n' "$USER1" "$1" \
  | "${DC[@]}" exec -T rspamd rspamc --user "$USER1" --from "$USER1" --rcpt x@outside.test --ip 172.30.0.1; }
if [ "${SMOKE_CLAMAV:-0}" = 1 ]; then
  echo "== virus scanning (ClamAV)"
  "${DC[@]}" ps --format '{{.Service}}' | grep -qx clamd || fail "clamd is not running with COMPOSE_PROFILES=clamav"
  EICAR='X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*'
  vscan() { printf 'From: %s\r\nTo: %s\r\nSubject: virus\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nsee attached\r\n--b\r\nContent-Type: application/octet-stream; name=eicar.com\r\nContent-Disposition: attachment; filename=eicar.com\r\n\r\n%s\r\n--b--\r\n' "$USER1" "$USER2" "$EICAR" \
    | "${DC[@]}" exec -T rspamd rspamc --user "$USER1" --from "$USER1" --rcpt "$USER2" --ip 172.30.0.1; }
  for _ in $(seq 30); do r=$(vscan); grep -q CLAM_VIRUS <<<"$r" && break; sleep 5; done
  grep -q CLAM_VIRUS <<<"$r" || fail "ClamAV did not find the EICAR test file: $(grep -E 'Action|CLAM' <<<"$r")"
  grep -qi "Action: reject" <<<"$r" || fail "a virus is not rejected: $(grep -E 'Action|CLAM' <<<"$r")"
  echo "virus scanning ok"
fi
for _ in $(seq 30); do r=$(dscan "card 4111 1111 1111 1111"); grep -q GENCORE_DLP <<<"$r" && break; sleep 5; done
grep -q "GENCORE_DLP .*smoke cards" <<<"$r" || fail "DLP monitor rule did not match: $(grep -E 'Action|GENCORE' <<<"$r")"
r=$(dscan "Diagnosis: flu. CNIC 35202-1234567-1")
grep -q 'Action: reject' <<<"$r" && grep -q GENCORE_DLP_BLOCK <<<"$r" || fail "DLP block rule did not refuse: $(grep -E 'Action|GENCORE' <<<"$r")"
r=$(dscan "nothing to see here"); grep -q GENCORE_DLP <<<"$r" && fail "DLP matched a clean message"
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT GENCORE_REDIS_HOST=redis; gencore-dlp run' || fail "gencore-dlp run"
[ "$(sql_q "SELECT COUNT(*) FROM emailpanel.dlp_incidents WHERE rule_name LIKE 'smoke%'")" -ge 2 ] || fail "DLP incidents not collected"
sql_q "SELECT matches FROM emailpanel.dlp_incidents" | grep -q "4111 1111" && fail "DLP stored a card number unmasked"
ctl dlp test "$USER1" x@outside.test "$(printf 'card 4111 1111 1111 1111' | base64 -w0)" | grep -q 'smoke cards' || fail "DLP test a message: $(ctl dlp test "$USER1" x@outside.test "$(printf 'card 4111111111111111' | base64 -w0)")"
sql_q "DELETE FROM emailpanel.dlp_rules" >/dev/null; sync_maps
echo "dlp ok"
# disclaimer on mail sent outside, tag on mail from outside (C-06)
sql_q "INSERT INTO emailpanel.settings (k, v) VALUES ('disclaimer_on','1'), ('disclaimer_text','Smoke disclaimer line'), ('external_tag_on','1'), ('external_tag','[EXT]')
  ON DUPLICATE KEY UPDATE v = VALUES(v)" >/dev/null
sync_maps
outside_mail() { printf 'From: %s\r\nTo: bob@example.net\r\nSubject: disclaimer\r\nMessage-ID: <%s@test>\r\nDate: %s\r\n\r\nhello\r\n' "$USER1" "$RANDOM" "$(date -R)" \
  | "${DC[@]}" exec -T rspamd rspamc --mime --user "$USER1" --from "$USER1" --rcpt bob@example.net --ip 172.30.0.20; }
for _ in $(seq 30); do r=$(outside_mail); grep -q 'Smoke disclaimer line' <<<"$r" && break; sleep 5; done
grep -q 'Smoke disclaimer line' <<<"$r" || fail "no disclaimer on mail sent outside: $(tail -5 <<<"$r")"
r=$(printf 'From: %s\r\nTo: %s\r\nSubject: inside\r\n\r\nhello\r\n' "$USER1" "$USER2" | "${DC[@]}" exec -T rspamd rspamc --mime --user "$USER1" --from "$USER1" --rcpt "$USER2" --ip 172.30.0.20)
grep -q 'Smoke disclaimer line' <<<"$r" && fail "disclaimer added to internal mail"
r=$(printf 'From: someone@outside.example\r\nTo: %s\r\nSubject: tagtest\r\nMessage-ID: <%s@outside.example>\r\n\r\nhello\r\n' "$USER2" "$RANDOM" \
  | "${DC[@]}" exec -T rspamd rspamc -j --from someone@outside.example --rcpt "$USER2" --ip 198.51.100.9)
python3 -c 'import json,sys; m=json.loads(sys.stdin.read()).get("milter",{}).get("add_headers",{}); v=lambda k: (m.get(k) or {}).get("value") if isinstance(m.get(k), dict) else m.get(k); sys.exit(0 if v("Subject")=="[EXT] tagtest" and v("X-GenCore-External")=="yes" else "milter reply: %r" % m)' <<<"$r" || fail "external tag"
sql_q "UPDATE emailpanel.settings SET v = '0' WHERE k IN ('disclaimer_on', 'external_tag_on')" >/dev/null; sync_maps
echo "mailtext ok"
# attachment policy (C-07, on by default): a program from outside is refused, also inside a zip; outgoing is not checked
att_mail() { python3 - "$1" "$2" <<'EOF2'
import base64, io, sys, zipfile
name, kind = sys.argv[1:]
exe = b'MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00' + b'\x00' * 48 + b'PE\x00\x00' + b'A' * 400
if kind == "zip":
    z = io.BytesIO(); zf = zipfile.ZipFile(z, 'w'); zf.writestr('invoice.exe', exe); zf.close(); exe = z.getvalue()
b = base64.encodebytes(exe).decode().replace('\n', '\r\n')
sys.stdout.write('Subject: att\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary="X"\r\n\r\n--X\r\nContent-Type: text/plain\r\n\r\nsee attached\r\n'
  '--X\r\nContent-Type: application/octet-stream; name="%s"\r\nContent-Disposition: attachment; filename="%s"\r\nContent-Transfer-Encoding: base64\r\n\r\n%s--X--\r\n' % (name, name, b))
EOF2
}
sync_maps
for _ in $(seq 30); do r=$(att_mail setup.exe exe | "${DC[@]}" exec -T rspamd rspamc --from z@outside.example --rcpt "$USER2" --ip 198.51.100.9); grep -q GENCORE_ATTACH_BLOCK <<<"$r" && break; sleep 5; done
grep -q 'Action: reject' <<<"$r" && grep -q GENCORE_ATTACH_BLOCK <<<"$r" || fail "attachment policy did not refuse an .exe: $(grep -E 'Action|GENCORE' <<<"$r")"
r=$(att_mail docs.zip zip | "${DC[@]}" exec -T rspamd rspamc --from z@outside.example --rcpt "$USER2" --ip 198.51.100.9)
grep -q 'GENCORE_ATTACH_BLOCK.*invoice.exe' <<<"$r" || fail "attachment policy missed an .exe in a zip: $(grep -E 'Action|GENCORE' <<<"$r")"
r=$(att_mail setup.exe exe | "${DC[@]}" exec -T rspamd rspamc --user "$USER1" --from "$USER1" --rcpt x@outside.example --ip 172.30.0.20)
grep -q GENCORE_ATTACH <<<"$r" && fail "attachment policy checked outgoing mail by default"
echo "attachments ok"
# impersonation (S-04, on by default): a look-alike of our domain scores, our own domain does not
lk=$(printf 'X%s' "${DOMAIN#?}")    # first letter changed
for _ in $(seq 30); do r=$(printf 'From: <ap@%s>\r\nTo: %s\r\nSubject: invoice\r\nMessage-ID: <%s@x.test>\r\n\r\nplease pay\r\n' "$lk" "$USER2" "$RANDOM" \
  | "${DC[@]}" exec -T rspamd rspamc --from "ap@$lk" --rcpt "$USER2" --ip 198.51.100.9); grep -q GENCORE_LOOKALIKE <<<"$r" && break; sleep 5; done
grep -q GENCORE_LOOKALIKE <<<"$r" || fail "look-alike domain $lk not flagged: $(grep -E 'Action|GENCORE' <<<"$r")"
echo "impersonation ok"
# hold for approval (C-04): a matching message waits in Postfix's hold queue until it is approved or refused
sql_q "INSERT INTO emailpanel.dlp_rules (name, mode, direction, scope, external_only, match_any, detectors, created) VALUES
  ('smoke hold', 'hold', 'out', '*', 1, 1, '[{\"t\":\"card\",\"n\":1}]', UNIX_TIMESTAMP())" >/dev/null
sync_maps
for _ in $(seq 30); do r=$(dscan "card 4111 1111 1111 1111"); grep -q GENCORE_DLP_HOLD <<<"$r" && break; sleep 5; done
grep -q GENCORE_DLP_HOLD <<<"$r" || fail "DLP hold rule not active: $(grep -E 'Action|GENCORE' <<<"$r")"
hold_send() { python3 - "$USER1" "$PASS" "$1" <<'EOF2'
import smtplib, ssl, sys
u1, pw, subj = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(u1, pw)
    s.sendmail(u1, ["bob@example.net"], "From: %s\r\nTo: bob@example.net\r\nSubject: %s\r\n\r\ncard 4111 1111 1111 1111\r\n" % (u1, subj))
EOF2
}
dlprun() { "${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT GENCORE_REDIS_HOST=redis; gencore-dlp run' >/dev/null; }
hold_id() { sql_q "SELECT id FROM emailpanel.dlp_holds WHERE subject = '$1' AND state = 'held'"; }
hold_send "hold one" || fail "submission of a message to hold"
hold_send "hold two" || fail "submission of a message to hold"
for _ in $(seq 30); do dlprun; [ -n "$(hold_id 'hold two')" ] && [ -n "$(hold_id 'hold one')" ] && break; sleep 2; done
H1=$(hold_id 'hold one'); H2=$(hold_id 'hold two')
[ -n "$H1" ] && [ -n "$H2" ] || fail "held messages not recorded: $(sql_q 'SELECT id, qid, subject, state FROM emailpanel.dlp_holds')"
Q1=$(sql_q "SELECT qid FROM emailpanel.dlp_holds WHERE id = $H1")
"${DC[@]}" exec -T postfix postqueue -j | grep "\"queue_id\": *\"$Q1\"" | grep -q '"queue_name": *"hold"' || fail "message $Q1 is not in Postfix's hold queue: $("${DC[@]}" exec -T postfix postqueue -j | head -c 600)"
ctl dlp hold-show "$H1" | grep -q '4111' || fail "hold-show"
ctl dlp hold-reject "$H1" smoke | grep -q '"state": *"rejected"' || fail "hold-reject: $(ctl dlp hold-reject "$H1" smoke)"
"${DC[@]}" exec -T postfix postqueue -j | grep -q "\"queue_id\": *\"$Q1\"" && fail "refused message still queued"
ctl dlp hold-release "$H2" smoke | grep -q '"state": *"released"' || fail "hold-release: $(ctl dlp hold-release "$H2" smoke)"
Q2=$(sql_q "SELECT qid FROM emailpanel.dlp_holds WHERE id = $H2")
"${DC[@]}" exec -T postfix postqueue -j | grep "\"queue_id\": *\"$Q2\"" | grep -q '"queue_name": *"hold"' && fail "approved message still on hold"
"${DC[@]}" exec -T postfix postsuper -d "$Q2" >/dev/null 2>&1 || true    # it cannot reach example.net from CI
sql_q "DELETE FROM emailpanel.dlp_rules" >/dev/null; sync_maps
echo "dlp hold ok"
# mailbox import (M-09): copy USER1's mail over IMAP into USER2 through the panel's job table and the controller
printf 'From: smoke@example.net\r\nTo: %s\r\nSubject: to be imported\r\nMessage-ID: <imp%s@example.net>\r\n\r\nhello\r\n' "$USER1" "$RANDOM" \
  | "${DC[@]}" exec -T dovecot doveadm save -u "$USER1" -m INBOX || fail "could not put a message in $USER1 for the import"
sql_q "INSERT INTO emailpanel.import_jobs (mailbox, src_host, src_port, src_tls, src_verify, src_user, auth, secret, folders, error, created)
  VALUES ('$USER2', '$HOST', 993, 'imaps', 0, '$USER1', 'password', '$PASS', '', '', UNIX_TIMESTAMP())" >/dev/null
ctl import start | grep -q '"ok":true' || fail "import start: $(ctl import start)"
for _ in $(seq 60); do st=$(sql_q "SELECT state FROM emailpanel.import_jobs ORDER BY id DESC LIMIT 1"); [ "$st" = done ] || [ "$st" = failed ] && break; sleep 2; done
[ "$st" = done ] || fail "import job: $st $(sql_q "SELECT error FROM emailpanel.import_jobs ORDER BY id DESC LIMIT 1")"
[ -z "$(sql_q "SELECT secret FROM emailpanel.import_jobs ORDER BY id DESC LIMIT 1")" ] || fail "import password not wiped"
[ "$(sql_q "SELECT copied > 0 FROM emailpanel.import_jobs ORDER BY id DESC LIMIT 1")" = 1 ] || fail "import copied nothing: $(sql_q "SELECT total, copied, folders, error FROM emailpanel.import_jobs ORDER BY id DESC LIMIT 1") / $USER2 INBOX: $("${DC[@]}" exec -T dovecot doveadm -f flow fetch -u "$USER2" 'uid hdr.subject' mailbox INBOX | tr '\n' ' ' | head -c 600)"
echo "import ok"
# retention (C-09): a policy previews through the controller; the nightly job runs (dry) and skips legal holds
sql_q "INSERT INTO emailpanel.retention_policies (id, scope, folder, days, created) VALUES (900, '*', 'Junk', 30, UNIX_TIMESTAMP());
  INSERT INTO emailpanel.legal_holds (target, reason, created) VALUES ('$USER1', 'smoke', UNIX_TIMESTAMP())" >/dev/null
ctl retention preview 900 | grep -q '"ok":true' || fail "retention preview: $(ctl retention preview 900)"
ctl retention preview 900 | grep -q "\"checked\":$(( $(sql_q "SELECT COUNT(*) FROM vmail.mailbox") - 1 ))" || fail "retention preview did not skip the legal hold: $(ctl retention preview 900)"
"${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; gencore-retention run --dry' | grep -q 'retention 900' || fail "retention run"
sql_q "DELETE FROM emailpanel.retention_policies; DELETE FROM emailpanel.legal_holds" >/dev/null
echo "retention ok"
# full-text search (S-02): a body word is found through the Flatcurve index
W="zebrafts$RANDOM"
printf 'From: smoke@example.net\r\nTo: %s\r\nSubject: fts\r\nMessage-ID: <fts%s@example.net>\r\n\r\nthe word is %s today\r\n' "$USER2" "$RANDOM" "$W" \
  | "${DC[@]}" exec -T dovecot doveadm save -u "$USER2" -m INBOX || fail "fts: save"
"${DC[@]}" exec -T dovecot doveadm index -u "$USER2" INBOX || fail "fts: index"
[ -n "$("${DC[@]}" exec -T dovecot doveadm search -u "$USER2" mailbox INBOX body "$W")" ] || fail "fts: word not found"
"${DC[@]}" exec -T dovecot sh -c "find /var/vmail -type d -name 'fts-flatcurve*' | head -1" | grep -q flatcurve || fail "fts: no Flatcurve index on disk"
echo "full-text search ok"
# REST API (I-03): a scoped key lists mailboxes and creates one; a missing scope and a wrong key are refused
AKS=$(head -c 300 /dev/urandom | tr -dc 'A-Za-z0-9' | head -c 40)
sql_q "INSERT INTO emailpanel.api_keys (name, prefix, hash, scopes, created) VALUES ('smoke', 'smk00001', SHA2('$AKS', 256), '[\"mailboxes:read\",\"mailboxes:write\"]', UNIX_TIMESTAMP())" >/dev/null
api() { "${DC[@]}" exec -T -e R="$1" -e M="$2" -e A="Bearer gck_smk00001_$3" -e B="${4:-}" panel php -r '
  $_GET=["r"=>getenv("R")]; $_SERVER["REQUEST_METHOD"]=getenv("M"); $_SERVER["HTTP_AUTHORIZATION"]=getenv("A"); $_SERVER["REMOTE_ADDR"]="127.0.0.1";
  stream_wrapper_unregister("php"); stream_wrapper_register("php", "SmokeIn"); class SmokeIn { public $context; private $d; private $p = 0;
    function stream_open() { $this->d = (string)getenv("B"); return true; } function stream_read($n) { $r = substr($this->d, $this->p, $n); $this->p += strlen($r); return $r; }
    function stream_eof() { return $this->p >= strlen($this->d); } function stream_stat() { return []; } }
  include "/opt/www/email-admin/api-v1.php";'; }
api /v1/mailboxes GET "$AKS" | grep -qF "\"$USER1\"" || fail "api: list mailboxes: $(api /v1/mailboxes GET "$AKS")"
api /v1/mailboxes POST "$AKS" "{\"email\":\"apinew@$DOMAIN\",\"name\":\"Api New\",\"quota_mb\":100}" | grep -q '"password"' || fail "api: create mailbox"
[ "$(sql_q "SELECT COUNT(*) FROM vmail.mailbox WHERE username = 'apinew@$DOMAIN'")" = 1 ] || fail "api: mailbox not in the database"
api /v1/stats GET "$AKS" | grep -q 'lacks the scope' || fail "api: missing scope not refused"
api /v1/domains GET wrongwrongwrongwrongwrongwrongwrongwrong | grep -q 'unknown or revoked' || fail "api: bad key not refused"
sql_q "SELECT COUNT(*) FROM emailpanel.audit_log WHERE admin = 'api:smoke' AND action = 'api-mailbox-create'" | grep -qx 1 || fail "api: create not audited"
echo "api ok"
# attack map (I-07): the helper answers through the controller (placing needs the DB-IP database, fetched in the background)
ctl attackmap points 24 | grep -q '"ok":true' || fail "attack map: $(ctl attackmap points 24)"
echo "attack map ok"
# rooms (I-05): an invitation to a room is accepted and put in its calendar; an overlapping one is declined
ROOM=room1@$DOMAIN
sql "INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
     VALUES ('$ROOM', '$HASH', 'Room One', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/r/o/o/room1/', 512, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1);
     INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES ('$ROOM', '$ROOM', '$DOMAIN', '$DOMAIN', 0, 1)"
sql_q "INSERT INTO emailpanel.resources (email, name, secret, created) VALUES ('$ROOM', 'Room One', '$PASS', UNIX_TIMESTAMP())" >/dev/null
invite() { python3 - "$USER1" "$PASS" "$ROOM" "$1" "$2" <<'EOF2'
import datetime as dt, smtplib, ssl, sys, uuid
from email.message import EmailMessage
u, pw, room, hours, title = sys.argv[1:]
s = (dt.datetime.now(dt.timezone.utc) + dt.timedelta(days=1)).replace(hour=int(hours), minute=0, second=0, microsecond=0)
f = lambda d: d.strftime("%Y%m%dT%H%M%SZ")
ics = "\r\n".join(["BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//smoke//EN", "METHOD:REQUEST", "BEGIN:VEVENT", "UID:" + str(uuid.uuid4()),
    "DTSTAMP:" + f(dt.datetime.now(dt.timezone.utc)), "DTSTART:" + f(s), "DTEND:" + f(s + dt.timedelta(hours=1)), "SUMMARY:" + title,
    "ORGANIZER:mailto:" + u, "ATTENDEE;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:" + room, "END:VEVENT", "END:VCALENDAR", ""])
m = EmailMessage(); m["From"] = u; m["To"] = room; m["Subject"] = "Invitation: " + title
m.set_content("meeting"); m.add_alternative(ics.encode(), maintype="text", subtype="calendar", params={"method": "REQUEST"})
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as c:
    c.starttls(context=ctx); c.login(u, pw); c.sendmail(u, [room], m.as_bytes())
EOF2
}
booked() { sql_q "SELECT state FROM emailpanel.resource_bookings WHERE summary = '$1'"; }
agent() { "${DC[@]}" exec -T -w /opt/gencore/webmail dovecot python3 -c 'from zcommail import resources; resources.run()'; }
invite 10 "smoke room A" || fail "rooms: invitation not sent"
for _ in $(seq 20); do agent >/dev/null 2>&1; [ -n "$(booked 'smoke room A')" ] && break; sleep 2; done
[ "$(booked 'smoke room A')" = accepted ] || fail "rooms: first booking not accepted ($(booked 'smoke room A'); $(sql_q "SELECT last_error FROM emailpanel.resources"))"
invite 10 "smoke room B" || fail "rooms: second invitation not sent"
for _ in $(seq 20); do agent >/dev/null 2>&1; [ -n "$(booked 'smoke room B')" ] && break; sleep 2; done
[ "$(booked 'smoke room B')" = declined ] || fail "rooms: overlapping booking not declined ($(booked 'smoke room B'))"
for _ in $(seq 15); do "${DC[@]}" exec -T dovecot doveadm search -u "$USER1" mailbox INBOX subject "Accepted: smoke room A" | grep -q . && break; sleep 2; done
"${DC[@]}" exec -T dovecot doveadm search -u "$USER1" mailbox INBOX subject "Accepted: smoke room A" | grep -q . || fail "rooms: the organiser got no answer"
echo "rooms ok"
# mail archive (C-08): switched on, a message is journaled into the store, found, read, exported; the chain verifies
JR=gencore-journal@$DOMAIN
sql "INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
     VALUES ('$JR', '$HASH', 'Journal', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/g/e/n/gencore-journal/', 0, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1);
     INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES ('$JR', '$JR', '$DOMAIN', '$DOMAIN', 0, 1)"
sql_q "REPLACE INTO emailpanel.settings (k, v) VALUES ('archive_journal', '$JR')" >/dev/null
ctl archive enable "$JR" | grep -q '"ok":true' || fail "archive: enable: $(ctl archive enable "$JR")"
AS="archive smoke $RANDOM"
python3 - "$USER1" "$PASS" "$USER2" "$AS" <<'EOF2' || fail "archive: send"
import smtplib, ssl, sys
u, pw, to, subj = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(u, pw)
    s.sendmail(u, [to], ("From: %s\r\nTo: %s\r\nSubject: %s\r\n\r\nkeep this\r\n" % (u, to, subj)).encode())
EOF2
arun() { "${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT; gencore-archive ingest'; }
for _ in $(seq 30); do arun >/dev/null 2>&1; [ -n "$(sql_q "SELECT id FROM emailpanel.archive WHERE subject = '$AS'")" ] && break; sleep 2; done
AID=$(sql_q "SELECT id FROM emailpanel.archive WHERE subject = '$AS'")
[ -n "$AID" ] || fail "archive: the message was not archived ($(ctl archive status))"
ctl archive show "$AID" | grep -q 'keep this' || fail "archive: show"
ctl archive verify | grep -q '"ok":true' || fail "archive: chain: $(ctl archive verify)"
sql_q "INSERT INTO emailpanel.archive_exports (ids, created) VALUES ('$AID', UNIX_TIMESTAMP())" >/dev/null
arun >/dev/null 2>&1
[ "$(sql_q "SELECT state FROM emailpanel.archive_exports ORDER BY id DESC LIMIT 1")" = done ] || fail "archive: export"
"${DC[@]}" exec -T -u www-data panel sh -c 'ls /var/lib/gencore/exports/*.zip >/dev/null && test -r "$(ls /var/lib/gencore/exports/*.zip | head -1)"' || fail "archive: the panel cannot read the export"
sql_q "UPDATE emailpanel.archive SET ts = ts + 1 WHERE id = $AID" >/dev/null
ctl archive verify | grep -q '"ok":false' || fail "archive: a changed entry was not detected"
sql_q "UPDATE emailpanel.archive SET ts = ts - 1 WHERE id = $AID" >/dev/null
ctl archive disable | grep -q '"ok":true' || fail "archive: disable"
echo "archive ok"
# updates from the panel (D-08): status answers, a request is left for the host job
ctl update status | grep -q '"current"' || fail "update status: $(ctl update status)"
ctl update request smoke | grep -q '"ok":true' || fail "update request: $(ctl update request smoke)"
"${DC[@]}" exec -T controller test -s /var/lib/gencore/settings/update-request || fail "update request not written"
"${DC[@]}" exec -T controller rm -f /var/lib/gencore/settings/update-request
ctl backup offsite-set none | grep '"ok": *true' >/dev/null || fail "backup offsite-set none: $(ctl backup offsite-set none)"
# quarantine (M-01): a message refused for its score is kept; panel preview; the user's release request delivers it
sql_q "INSERT INTO emailpanel.spam_settings (owner, junk_score, reject_score) VALUES ('$USER2', 0.2, 0.5)" >/dev/null
sync_maps
QS="quarantine test $RANDOM"
qscan() { printf 'From: offers@q.test\r\nTo: %s\r\nSubject: %s\r\nMessage-ID: <%s@q.test>\r\n\r\nbuy now cheap pills best offer\r\n' "$USER2" "$QS" "$RANDOM" \
  | "${DC[@]}" exec -T rspamd rspamc --from offers@q.test --rcpt "$USER2" --ip 198.51.100.9 --helo mx.q.test; }
for _ in $(seq 30); do r=$(qscan); grep 'Action: reject' >/dev/null <<<"$r" && break; sleep 5; done
grep 'Action: reject' >/dev/null <<<"$r" || fail "test message not refused: $(grep -E 'Action|Score' <<<"$r")"
qrun() { "${DC[@]}" exec -T controller bash -c 'export GENCORE_DB_HOST=mariadb GENCORE_DB_USER=gencore_maint GENCORE_DB_PASSWORD=$DB_PASS_MAINT GENCORE_REDIS_HOST=redis; gencore-quarantine run'; }
qrun || fail "gencore-quarantine run"
QID=$(sql_q "SELECT id FROM emailpanel.quarantine WHERE rcpt = '$USER2' AND subject = '$QS' AND state = 'held'")
[ -n "$QID" ] || fail "refused message not in the quarantine: $(sql_q 'SELECT COUNT(*) FROM emailpanel.quarantine')"
ctl quarantine show "$QID" | grep 'cheap pills' >/dev/null || fail "panel preview: $(ctl quarantine show "$QID")"
sql_q "UPDATE emailpanel.quarantine SET release_req = 1 WHERE id = $QID" >/dev/null
qrun
[ "$(sql_q "SELECT state FROM emailpanel.quarantine WHERE id = $QID")" = released ] || fail "release request not done"
"${DC[@]}" exec -T dovecot doveadm search -u "$USER2" mailbox INBOX subject "$QS" | grep . >/dev/null || fail "released message not in the inbox"
sql_q "DELETE FROM emailpanel.spam_settings" >/dev/null; sync_maps
echo "quarantine ok"
# routing (M-06): alias domain, catch-all and BCC rows (written by the panel's Routing tab) resolve in Postfix
sql_q "INSERT INTO vmail.alias_domain (alias_domain, target_domain, created, modified, active) VALUES ('alias.test', '$DOMAIN', NOW(), NOW(), 1);
  INSERT INTO vmail.forwardings (address, forwarding, domain, dest_domain, active) VALUES ('$DOMAIN', '$USER2', '$DOMAIN', '$DOMAIN', 1);
  INSERT INTO vmail.recipient_bcc_domain (domain, bcc_address, created, modified, active) VALUES ('$DOMAIN', '$USER2', NOW(), NOW(), 1)" >/dev/null
pq() { "${DC[@]}" exec -T postfix postmap -q "$1" "mysql:/etc/postfix/mysql/$2.cf"; }
[ "$(pq alias.test virtual_mailbox_domains)" = alias.test ] || fail "alias domain not accepted"
pq alice@alias.test domain_alias_maps | grep -F "$USER1" >/dev/null || fail "alias domain does not map to $USER1"
[ "$(pq nobody@$DOMAIN catchall_maps)" = "$USER2" ] || fail "catch-all not applied"
[ "$(pq "$USER1" recipient_bcc_maps_domain)" = "$USER2" ] || fail "domain BCC not applied"
sql_q "DELETE FROM vmail.alias_domain; DELETE FROM vmail.forwardings WHERE address = '$DOMAIN'; DELETE FROM vmail.recipient_bcc_domain" >/dev/null
echo "routing ok"
# DKIM manager (M-08): rotate to a new selector, mail is signed with it
ctl dkim list | grep "\"$DOMAIN\":{\"active\":\"dkim\"" >/dev/null || fail "dkim list: $(ctl dkim list)"
ctl dkim create "$DOMAIN" gctest | grep '"ok":true' >/dev/null || fail "dkim create: $(ctl dkim create "$DOMAIN" gctest)"
ctl dkim delete "$DOMAIN" dkim | grep 'in use' >/dev/null || fail "the key in use could be deleted"
ctl dkim activate "$DOMAIN" gctest | grep '"ok":true' >/dev/null || fail "dkim activate"
signed() { printf 'From: %s\r\nTo: bob@example.net\r\nSubject: dkim\r\nMessage-ID: <%s@test>\r\nDate: %s\r\n\r\nhello\r\n' "$USER1" "$RANDOM" "$(date -R)" \
  | "${DC[@]}" exec -T rspamd rspamc --mime --user "$USER1" --from "$USER1" --rcpt bob@example.net --ip 172.30.0.20; }
for _ in $(seq 30); do r=$(signed); grep 's=gctest' >/dev/null <<<"$r" && break; sleep 5; done
grep 's=gctest' >/dev/null <<<"$r" || fail "not signed with the new DKIM selector: $(grep -i dkim <<<"$r" | head -3)"
ctl dkim activate "$DOMAIN" dkim >/dev/null; ctl dkim delete "$DOMAIN" gctest | grep '"ok":true' >/dev/null || fail "dkim delete"
echo "controller ok"

# after the import test: it adds a message to $USER2's Inbox, which the import test does not expect
echo "== webmail workers and live updates (S-01)"
nw=$("${DC[@]}" exec -T webmail sh -c 'for p in /proc/[0-9]*; do tr "\0" " " < $p/cmdline 2>/dev/null; echo; done' | grep -c 'spawn_main' || true)
[ "$nw" -ge 2 ] || fail "webmail runs $nw worker process(es), expected WEBMAIL_WORKERS=2"
# sign in inside the webmail container: by now this address has used up nginx's 10 sign-ins a minute
LJ=$(mktemp)
CK=$("${DC[@]}" exec -T -e U="$USER2" -e P="$PASS" webmail python3 -c '
import http.client, json, os
c = http.client.HTTPConnection("127.0.0.1", 8095, timeout=30)
c.request("POST", "/app/api/login", body=json.dumps({"email": os.environ["U"], "password": os.environ["P"], "remember": False}),
          headers={"Content-Type": "application/json", "X-ZM": "1"})
r = c.getresponse(); r.read()
print("; ".join(v.split(";", 1)[0] for k, v in r.getheaders() if k.lower() == "set-cookie"))')
[ -n "$CK" ] || fail "webmail sign-in for the live-update test"
evpids=()
for i in 1 2 3 4; do wcurl -N -H "Cookie: $CK" --max-time 60 "https://$HOST/app/api/events" >"$LJ.ev$i" 2>/dev/null & evpids+=($!); done
sleep 8
subj="live update $(date +%s)"
printf 'From: %s\r\nTo: %s\r\nSubject: %s\r\n\r\nhello\r\n' "$USER1" "$USER2" "$subj" | "${DC[@]}" exec -T dovecot doveadm save -u "$USER2"
for _ in $(seq 40); do
  n=0; for i in 1 2 3 4; do grep -qF "$subj" "$LJ.ev$i" && n=$((n + 1)); done
  [ "$n" = 4 ] && break; sleep 1
done
kill "${evpids[@]}" 2>/dev/null || true; wait "${evpids[@]}" 2>/dev/null || true
[ "$n" = 4 ] || fail "live update reached $n of 4 open windows: $(head -c 300 "$LJ.ev1")"
leases=$("${DC[@]}" exec -T redis redis-cli --scan --pattern "gencore:webmail:lead:$USER2" | wc -l)
[ "$leases" = 1 ] || fail "expected one worker watching $USER2, found $leases leases"
rm -f "$LJ" "$LJ".ev*
echo "live updates ok ($nw workers, one IMAP watcher for 4 windows)"

echo "== mailing lists (I-04)"
LADDR="smoke-list@$DOMAIN"
sql_q "INSERT INTO vmail.maillists (address, domain, transport, accesspolicy, name, mlid, settings, created, modified, active)
  VALUES ('$LADDR', '$DOMAIN', 'gencore-list:$LADDR', 'public', 'Smoke List', MD5(RAND()), '{\"posting\":\"members\",\"prefix\":\"[Smoke]\"}', NOW(), NOW(), 1)" >/dev/null
LID=$(sql_q "SELECT id FROM vmail.maillists WHERE address = '$LADDR'")
sql_q "INSERT INTO vmail.list_members (list_id, email, status, moderator, created, updated) VALUES
  ($LID, '$USER1', 'active', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()), ($LID, '$USER2', 'active', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())" >/dev/null
# a local mailbox that is not a member posts too: it must be held for the moderator
sql "INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active)
     VALUES ('stranger@$DOMAIN', '$HASH', 'stranger', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '$DOMAIN/s/t/r/stranger/', 100, '$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1)"
sql "INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES ('stranger@$DOMAIN', 'stranger@$DOMAIN', '$DOMAIN', '$DOMAIN', 0, 1)"
python3 - "$USER1" "$PASS" "$LADDR" "stranger@$DOMAIN" <<'EOF2' || fail "list post"
import smtplib, ssl, sys
u, pw, lst, stranger = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
for who, subj in ((u, "list post"), (stranger, "from a stranger")):
    with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
        s.starttls(context=ctx); s.login(who, pw)
        s.sendmail(who, [lst], ("From: %s <%s>\r\nTo: %s\r\nSubject: %s\r\n\r\nhello\r\n"
                                % ("Alice" if who == u else "Stranger", who, lst, subj)).encode())
EOF2
for _ in $(seq 45); do
  h=$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER2" hdr mailbox INBOX subject "[Smoke] list post" 2>/dev/null || true)
  [ -n "$h" ] && break; sleep 2
done
[ -n "$h" ] || fail "list post not delivered to $USER2: $("${DC[@]}" exec -T postfix postqueue -p | tail -5)"
grep -q "^From: Alice via Smoke List <$LADDR>" <<<"$h" || fail "list From not rewritten: $(grep -i '^from:' <<<"$h")"
grep -q '^List-Unsubscribe-Post: List-Unsubscribe=One-Click' <<<"$h" || fail "no one-click unsubscribe header"
grep -q "^Return-Path: <smoke-list+bounce-" <<<"$h" || fail "list copy has no per-member bounce address"
grep -q '^DKIM-Signature:' <<<"$h" || fail "list copy not DKIM-signed"
for _ in $(seq 30); do HID=$(sql_q "SELECT id FROM vmail.list_held WHERE list_id = $LID AND status = 'held' LIMIT 1"); [ -n "$HID" ] && break; sleep 2; done
[ -n "$HID" ] || fail "a stranger's post was not held for the moderator"
ctl lists release "$HID" smoke | grep -q '"sent": *2' || fail "list release: $(ctl lists release "$HID" smoke)"
URL=$(sed -n 's/^List-Unsubscribe: <\([^>]*\)>.*/\1/p' <<<"$h" | tr -d '\r')
[[ "$URL" == "https://$HOST/app/api/lists/u?"* ]] || fail "unsubscribe link: $URL"
[ "$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$HOST:443:127.0.0.1" -X POST -d 'List-Unsubscribe=One-Click' "$URL")" = 200 ] || fail "one-click unsubscribe"
[ "$(sql_q "SELECT status FROM vmail.list_members WHERE list_id = $LID AND email = '$USER2'")" = unsubscribed ] || fail "one-click unsubscribe did not unsubscribe"
echo "mailing lists ok"

echo "== directory sign-in (I-01)"
# a real OpenLDAP on the project network; the service password has a % to check Dovecot reads it literally
LDPW='svc%Pass-1'; LBASE='dc=gencore,dc=test'
docker run -d --name gencore-smoke-ldap --network gencore-smoke_gencore --network-alias ldap \
  -e LDAP_ORGANISATION=Smoke -e LDAP_DOMAIN=gencore.test -e LDAP_ADMIN_PASSWORD="$LDPW" -e LDAP_TLS_VERIFY_CLIENT=never \
  osixia/openldap:1.5.0 >/dev/null || fail "could not start the test directory"
ldx() { docker exec -i gencore-smoke-ldap "$@"; }
for _ in $(seq 40); do ldx ldapsearch -x -H ldap://localhost -b "$LBASE" -D "cn=admin,$LBASE" -w "$LDPW" -s base >/dev/null 2>&1 && break; sleep 2; done
ldx ldapadd -x -H ldap://localhost -D "cn=admin,$LBASE" -w "$LDPW" >/dev/null <<EOF2 || fail "ldapadd"
dn: ou=people,$LBASE
objectClass: organizationalUnit
ou: people

dn: uid=dora,ou=people,$LBASE
objectClass: inetOrgPerson
uid: dora
cn: Dora Directory
sn: Directory
displayName: Dora Directory
mail: dora@$DOMAIN
userPassword: Dora-pw-1

dn: uid=eve,ou=people,$LBASE
objectClass: inetOrgPerson
uid: eve
cn: Eve Leaver
sn: Leaver
mail: eve@$DOMAIN
userPassword: Eve-pw-1

dn: uid=zed,ou=people,$LBASE
objectClass: inetOrgPerson
uid: zed
cn: Zed Elsewhere
sn: Elsewhere
mail: zed@elsewhere.example
userPassword: Zed-pw-1
EOF2
for kv in "ldap_kind=openldap" "ldap_uri=ldap://ldap" "ldap_tls=starttls" "ldap_verify=0" "ldap_bind_dn=cn=admin,$LBASE" \
          "ldap_bind_pw=$LDPW" "ldap_base=$LBASE" "ldap_sync=1" "ldap_create=1" "ldap_disable=1" "ldap_quota=100"; do
  sql_q "INSERT INTO emailpanel.settings (k, v) VALUES ('${kv%%=*}', '${kv#*=}') ON DUPLICATE KEY UPDATE v = VALUES(v)" >/dev/null
done
ctl ldap test | grep -q '"found": *2' || fail "ldap test: $(ctl ldap test)"
ctl ldap preview | grep -q '"create": *\[{"address": *"dora@' || fail "ldap preview: $(ctl ldap preview)"
ctl ldap sync | grep -q '"create": *2' || fail "ldap sync: $(ctl ldap sync)"
[ "$(sql_q "SELECT CONCAT(auth_source, ':', password, ':', name) FROM vmail.mailbox WHERE username = 'dora@$DOMAIN'")" = "ldap::Dora Directory" ] \
  || fail "directory mailbox: $(sql_q "SELECT auth_source, name FROM vmail.mailbox WHERE username = 'dora@$DOMAIN'")"
sql_q "INSERT INTO emailpanel.settings (k, v) VALUES ('ldap_on', '1') ON DUPLICATE KEY UPDATE v = '1'" >/dev/null
ctl ldap apply | grep -q '"ok": *true' || fail "ldap apply: $(ctl ldap apply)"
imap_ok() { python3 - "$1" "$2" <<'EOF2'
import imaplib, ssl, sys
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
try:
    m = imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx); m.login(sys.argv[1], sys.argv[2]); m.logout()
except imaplib.IMAP4.error:
    sys.exit(1)
EOF2
}
imap_ok "dora@$DOMAIN" 'Dora-pw-1' || fail "directory password refused over IMAP: $("${DC[@]}" logs --tail 15 dovecot 2>&1 | grep -i 'ldap\|auth' | tail -5)"
imap_ok "dora@$DOMAIN" 'wrong-pw' && fail "wrong directory password accepted"
imap_ok "$USER1" "$PASS" || fail "a local mailbox cannot sign in with directory sign-in on"
imap_ok "zed@elsewhere.example" 'Zed-pw-1' && fail "a directory person without a mailbox signed in"
wl=$("${DC[@]}" exec -T -e U="dora@$DOMAIN" -e P='Dora-pw-1' webmail python3 -c '
import http.client, json, os
def call(path, body, ck=""):
    c = http.client.HTTPConnection("127.0.0.1", 8095, timeout=30)
    c.request("POST", path, body=json.dumps(body), headers={"Content-Type": "application/json", "X-ZM": "1", "Cookie": ck})
    r = c.getresponse(); r.read()
    return r.status, "; ".join(v.split(";", 1)[0] for k, v in r.getheaders() if k.lower() == "set-cookie")
st, ck = call("/app/api/login", {"email": os.environ["U"], "password": os.environ["P"], "remember": False})
pw, _ = call("/app/api/password", {"email": os.environ["U"], "current": os.environ["P"], "new": "Another-pw-2345"}, ck)
print(st, pw)')
[ "$wl" = "200 400" ] || fail "webmail with a directory account (sign-in, password change refused): $wl"
[ "$(sql_q "SELECT password FROM vmail.mailbox WHERE username = 'dora@$DOMAIN'")" = "" ] || fail "a directory password was stored"
ldx ldapdelete -x -H ldap://localhost -D "cn=admin,$LBASE" -w "$LDPW" "uid=eve,ou=people,$LBASE" || fail "ldapdelete"
ctl ldap sync | grep -q '"disable": *1' || fail "ldap sync after a leaver: $(ctl ldap sync)"
[ "$(sql_q "SELECT active FROM vmail.mailbox WHERE username = 'eve@$DOMAIN'")" = 0 ] || fail "leaver not switched off"
sql_q "UPDATE emailpanel.settings SET v = '0' WHERE k = 'ldap_on'" >/dev/null
ctl ldap apply | grep -q '"ok": *true' || fail "ldap apply (off)"
imap_ok "dora@$DOMAIN" 'Dora-pw-1' && fail "directory sign-in still works after switching it off"
docker rm -f gencore-smoke-ldap >/dev/null
echo "directory sign-in ok"

echo "== single sign-on (I-02)"
docker run -d --name gencore-smoke-idp --network gencore-smoke_gencore --network-alias idp --entrypoint python3 \
  -v "$(cd .. && pwd)/tools/mock-oidc.py:/mock-oidc.py:ro" \
  "$(docker inspect gencore-smoke-webmail-1 --format '{{.Config.Image}}')" /mock-oidc.py >/dev/null || fail "could not start the test identity provider"
for kv in oidc_on=1 oidc_panel=1 oidc_issuer=http://idp:8080 oidc_client_id=smoke-client oidc_client_secret=smoke-secret \
          oidc_claim=email oidc_allow_http=1 "oidc_label=Sign in with Smoke"; do
  sql_q "INSERT INTO emailpanel.settings (k, v) VALUES ('${kv%%=*}', '${kv#*=}') ON DUPLICATE KEY UPDATE v = VALUES(v)" >/dev/null
done
sleep 2
idp_go() {   # the browser's visit to the provider: follow its sign-in for $2 and print where it sends the browser back
  docker exec -i gencore-smoke-idp python3 - "$1" "$2" <<'EOF2'
import sys, urllib.parse, urllib.request
class N(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
url = sys.argv[1] + "&" + urllib.parse.urlencode({"mock_user": sys.argv[2]})
try:
    urllib.request.build_opener(N).open(url)
except urllib.error.HTTPError as e:
    print(e.headers.get("Location", ""))
EOF2
}
wcurl "https://$HOST/app/api/sso" | grep -q '"label": *"Sign in with Smoke"' || fail "webmail SSO info: $(wcurl "https://$HOST/app/api/sso")"
SJ=$(mktemp)
loc=$(wcurl -c "$SJ" -b "$SJ" -o /dev/null -w '%{redirect_url}' "https://$HOST/app/api/sso/start?next=/app/")
[[ "$loc" == http://idp:8080/authorize\?* ]] || fail "SSO start did not go to the provider: $loc"
back=$(idp_go "$loc" "$USER1")
[[ "$back" == "https://$HOST/app/api/sso/callback?"* ]] || fail "provider did not send the browser back: $back"
r=$(wcurl -c "$SJ" -b "$SJ" -o /dev/null -w '%{http_code} %{redirect_url}' "$back")
[ "$r" = "303 https://$HOST/app/" ] || fail "SSO callback: $r"
wcurl -b "$SJ" "https://$HOST/app/api/me" | grep -q "$USER1" || fail "not signed in after SSO: $(wcurl -b "$SJ" "https://$HOST/app/api/me" | head -c 300)"
[ "$(wcurl -b "$SJ" -o /dev/null -w '%{http_code}' "https://$HOST/app/api/a/$USER1/folders")" = 200 ] || fail "IMAP through the SSO sign-in"
[ "$(sql_q "SELECT COUNT(*) FROM vmail.webmail_tokens WHERE username = '$USER1'")" = 1 ] || fail "no SSO mail secret"
[ "$(wcurl -c "$SJ" -b "$SJ" -o /dev/null -w '%{redirect_url}' "$back")" = "https://$HOST/app/?sso_error=The%20sign-in%20took%20too%20long%20or%20was%20started%20elsewhere.%20Try%20again." ] \
  || fail "an SSO answer was accepted twice"
[ "$(wcurl -b "$SJ" -X POST -H 'X-ZM: 1' -o /dev/null -w '%{http_code}' "https://$HOST/app/api/logout")" = 200 ] || fail "SSO sign-out"
[ "$(sql_q "SELECT COUNT(*) FROM vmail.webmail_tokens WHERE username = '$USER1'")" = 0 ] || fail "SSO mail secret kept after sign-out"
loc=$(wcurl -c "$SJ" -b "$SJ" -o /dev/null -w '%{redirect_url}' "https://$HOST/app/api/sso/start")
r=$(wcurl -c "$SJ" -b "$SJ" -o /dev/null -w '%{redirect_url}' "$(idp_go "$loc" "nobody@$DOMAIN")")
[[ "$r" == *sso_error=There%20is%20no%20mailbox* ]] || fail "SSO for an address without a mailbox: $r"
loc=$(wcurl -o /dev/null -w '%{redirect_url}' "https://$HOST/app/api/sso/start")
r=$(wcurl -o /dev/null -w '%{redirect_url}' "$(idp_go "$loc" "$USER1")")
[[ "$r" == *sso_error=The%20sign-in%20was%20started%20in%20another%20browser* ]] || fail "SSO answer accepted without the browser cookie: $r"
# panel: the provider replaces the password; the panel's own second step follows
PJ=$(mktemp)
loc=$(wcurl -c "$PJ" -b "$PJ" -o /dev/null -w '%{redirect_url}' "https://$HOST/admin/sso-login.php?start=1")
[[ "$loc" == http://idp:8080/authorize\?* ]] || fail "panel SSO start: $loc"
back=$(idp_go "$loc" "$ADMIN")
[[ "$back" == "https://$HOST/admin/sso-login.php?"* ]] || fail "panel SSO: provider did not send back: $back"
pg=$(wcurl -c "$PJ" -b "$PJ" -L "$back")
grep -qE 'Set up two-step sign-in|Enter your code|Verify it is you' <<<"$pg" || fail "panel SSO did not lead to the second step: $(grep -oE '<h1>[^<]*|msg err[^<]*<[^<]*' <<<"$pg" | head -3 | tr '\n' ' ')"
loc=$(wcurl -c "$PJ" -b "$PJ" -o /dev/null -w '%{redirect_url}' "https://$HOST/admin/sso-login.php?start=1")
pg=$(wcurl -c "$PJ" -b "$PJ" -L "$(idp_go "$loc" "$USER2")")
grep -qE "is not a panel administrator|Too many failed attempts" <<<"$pg" \
  || fail "panel SSO for a non-administrator: $(grep -oE '<h1>[^<]*|msg err[^<]*<[^<]*' <<<"$pg" | head -3 | tr '\n' ' ')"
[ "$(wcurl -c "$PJ" -b "$PJ" -o /dev/null -w '%{http_code}' "https://$HOST/admin/index.php")" = 302 ] || fail "panel SSO let a non-administrator in"
sql_q "UPDATE emailpanel.settings SET v = '0' WHERE k IN ('oidc_on', 'oidc_panel')" >/dev/null
wcurl "https://$HOST/app/api/sso" | grep -q '"on": *false' || fail "SSO still on"
docker rm -f gencore-smoke-idp >/dev/null; rm -f "$SJ" "$PJ"
echo "single sign-on ok"

echo "== secure messages (S-05a)"
sql_q "INSERT INTO emailpanel.settings (k, v) VALUES ('secure_on', '1') ON DUPLICATE KEY UPDATE v = '1'" >/dev/null
OUT="partner@outside.test"
sec_send() {   # $1 subject, $2 extra header line or "", $3 body
  python3 - "$USER1" "$PASS" "$USER2" "$OUT" "$1" "$2" "$3" <<'EOF2'
import smtplib, ssl, sys
u1, pw, u2, out, subj, extra, body = sys.argv[1:]
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
msg = ("From: Alice <%s>\r\nTo: %s, %s\r\nSubject: %s\r\n%sMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=b1\r\n\r\n"
       "--b1\r\nContent-Type: text/plain\r\n\r\n%s\r\n--b1\r\nContent-Type: text/plain; name=lab.txt\r\n"
       "Content-Disposition: attachment; filename=lab.txt\r\n\r\nresult: negative\r\n--b1--\r\n") % (u1, u2, out, subj, (extra + "\r\n") if extra else "", body)
with smtplib.SMTP("127.0.0.1", 587, timeout=30) as s:
    s.starttls(context=ctx); s.login(u1, pw)
    s.sendmail(u1, [u2, out], msg.encode())
EOF2
}
sec_send "secure one" "X-GenCore-Secure: sender" "the patient's results are attached" || fail "secure send"
for _ in $(seq 40); do SID=$(sql_q "SELECT id FROM vmail.secure_messages WHERE subject = 'secure one' AND recipient = '$OUT'"); [ -n "$SID" ] && break; sleep 2; done
[ -n "$SID" ] || fail "no secure message stored: $("${DC[@]}" logs --tail 30 postfix 2>&1 | grep -i 'secure\|filter' | tail -5)"
for _ in $(seq 30); do h=$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER2" hdr mailbox INBOX subject "secure one" 2>/dev/null || true); [ -n "$h" ] && break; sleep 2; done
[ -n "$h" ] || fail "the inside recipient did not get the secure message"
grep -qi '^X-GenCore-Secure' <<<"$h" && fail "the secure header reached the inside recipient"
# the notice to the outside address bounces in CI (.test does not exist); the bounce brings the link back to the sender
LINK=""
for _ in $(seq 40); do
  LINK=$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER1" text mailbox INBOX BODY "sent you a secure message" 2>/dev/null | python3 -c '
import email, email.policy, re, sys
raw = sys.stdin.buffer.read()
i = raw.find(b"\ntext:")
m = email.message_from_bytes(raw[i + 6:] if i >= 0 else raw, policy=email.policy.default)
for p in m.walk():
    if p.get_content_maintype() == "text":
        t = p.get_payload(decode=True) or b""
        f = re.search(rb"https://[^\s\"<>]+/app/api/secure/v\?i=%s&k=[A-Za-z0-9_-]+" % sys.argv[1].encode(), t)
        if f: print(f.group(0).decode()); break
' "$SID" || true)
  [ -n "$LINK" ] && break; sleep 3
done
[ -n "$LINK" ] || fail "could not find the secure link (the notice's bounce did not come back)"
grep -q "secure one" <<<"$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER1" text mailbox INBOX BODY "sent you a secure message" 2>/dev/null | grep -i '^Subject: Alice sent you')" \
  && fail "the notice carries the subject"
SK=${LINK##*&k=}
p=$(wcurl "$LINK"); grep -q "Send me a code" <<<"$p" || fail "portal first page: $(head -c 300 <<<"$p")"
[ "$(wcurl -o /dev/null -w '%{http_code}' "${LINK%&k=*}&k=AAAA${SK:4}")" = 404 ] || fail "portal opened with a wrong key"
p=$(wcurl -X POST --data-urlencode "i=$SID" --data-urlencode "k=$SK" "https://$HOST/app/api/secure/code")
grep -q "Enter the code" <<<"$p" || fail "portal code step: $(head -c 300 <<<"$p")"
# the code went by mail to the outside address (not deliverable in CI): put a known one in its place
sql_q "UPDATE vmail.secure_messages SET code_hash = SHA2('$SID:424242', 256), code_expires = UNIX_TIMESTAMP() + 600, code_tries = 0 WHERE id = $SID" >/dev/null
wcurl -X POST --data-urlencode "i=$SID" --data-urlencode "k=$SK" -d code=111111 "https://$HOST/app/api/secure/verify" | grep -q "not right" || fail "portal accepted a wrong code"
XJ=$(mktemp)
[ "$(wcurl -c "$XJ" -b "$XJ" -o /dev/null -w '%{http_code}' -X POST --data-urlencode "i=$SID" --data-urlencode "k=$SK" -d code=424242 "https://$HOST/app/api/secure/verify")" = 303 ] \
  || fail "portal did not accept the right code"
p=$(wcurl -b "$XJ" "$LINK"); grep -q "the patient&#x27;s results are attached\|the patient's results are attached" <<<"$p" || fail "portal does not show the message: $(head -c 400 <<<"$p")"
att=$(grep -o 'a?i=[0-9]*&amp;k=[A-Za-z0-9_-]*&amp;p=[0-9]*' <<<"$p" | head -1 | sed 's/&amp;/\&/g')
[ "$(wcurl -b "$XJ" "https://$HOST/app/api/secure/$att")" = "result: negative" ] || fail "portal attachment download"
wcurl -b "$XJ" -X POST --data-urlencode "i=$SID" --data-urlencode "k=$SK" --data-urlencode "text=Thanks, received." "https://$HOST/app/api/secure/reply" | grep -q "Your reply was sent" || fail "portal reply"
for _ in $(seq 30); do r=$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER1" hdr mailbox INBOX subject "Re: secure one" 2>/dev/null || true); [ -n "$r" ] && break; sleep 2; done
[ -n "$r" ] || fail "the portal reply did not reach the sender"
[ "$(sql_q "SELECT opened > 0 FROM vmail.secure_messages WHERE id = $SID")" = 1 ] || fail "opening not recorded"
sql_q "UPDATE vmail.secure_messages SET revoked = 1 WHERE id = $SID" >/dev/null
wcurl -b "$XJ" "$LINK" | grep -q "no longer available" || fail "a withdrawn message still opens"
rm -f "$XJ"
# a data protection rule in mode "send securely" (milter_header_checks path)
sql_q "INSERT INTO emailpanel.dlp_rules (name, mode, direction, scope, external_only, match_any, detectors, created) VALUES
  ('smoke secure', 'secure', 'out', '*', 1, 1, '[{\"t\":\"words\",\"n\":1,\"w\":[\"zebracrossing\"]}]', UNIX_TIMESTAMP())" >/dev/null
sync_maps
for _ in $(seq 30); do r=$(dscan "zebracrossing"); grep -q GENCORE_DLP_SECURE <<<"$r" && break; sleep 5; done
sec_send "secure by rule" "" "about the zebracrossing project" || fail "send for the secure rule"
for _ in $(seq 40); do v=$(sql_q "SELECT via FROM vmail.secure_messages WHERE subject = 'secure by rule' AND recipient = '$OUT'"); [ -n "$v" ] && break; sleep 2; done
[ "$v" = rule ] || fail "the 'send securely' rule did not send it securely: '$v' $(grep -E 'Action|GENCORE' <<<"$r")"
sql_q "DELETE FROM emailpanel.dlp_rules WHERE name = 'smoke secure'" >/dev/null; sync_maps
echo "secure messages ok"

echo "== S/MIME (S-05b)"
SM=$(mktemp -d)
openssl req -x509 -newkey rsa:2048 -nodes -keyout "$SM/ca.key" -out "$SM/ca.pem" -days 30 -subj "/CN=Smoke CA" 2>/dev/null
for u in "$USER1" "$USER2"; do
  openssl req -newkey rsa:2048 -nodes -keyout "$SM/$u.key" -out "$SM/$u.csr" -subj "/CN=${u%@*}/emailAddress=$u" 2>/dev/null
  printf 'subjectAltName=email:%s\nextendedKeyUsage=emailProtection\nkeyUsage=digitalSignature,keyEncipherment\n' "$u" > "$SM/ext"
  openssl x509 -req -in "$SM/$u.csr" -CA "$SM/ca.pem" -CAkey "$SM/ca.key" -CAcreateserial -out "$SM/$u.pem" -days 30 -extfile "$SM/ext" 2>/dev/null
  openssl pkcs12 -export -inkey "$SM/$u.key" -in "$SM/$u.pem" -certfile "$SM/ca.pem" -out "$SM/$u.p12" -passout pass:p12-pass
done
slogin() {   # $1 user, $2 cookie jar
  local lc
  for _ in $(seq 8); do
    lc=$(curl -sk -c "$2" --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{http_code}' -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' \
      -d "{\"email\":\"$1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")
    [ "$lc" = 200 ] && return 0; sleep 8
  done
  fail "webmail sign-in for S/MIME ($1): HTTP $lc"
}
sj() { local jar=$1; shift; curl -sk -b "$jar" --resolve "$HOST:443:127.0.0.1" -H 'X-ZM: 1' -H 'Content-Type: application/json' "$@"; }
J1="$SM/j1"; J2="$SM/j2"; slogin "$USER1" "$J1"; slogin "$USER2" "$J2"
up() { python3 -c 'import base64,json,sys; print(json.dumps({"p12": base64.b64encode(open(sys.argv[1],"rb").read()).decode(), "password": sys.argv[2]}))' "$SM/$1.p12" "$2"; }
r=$(sj "$J1" -X POST -d "$(up "$USER1" wrong)" "https://$HOST/app/api/a/$USER1/smime"); grep -q "check the password" <<<"$r" || fail "S/MIME: wrong file password accepted: $r"
r=$(sj "$J1" -X POST -d "$(up "$USER2" p12-pass)" "https://$HOST/app/api/a/$USER1/smime"); grep -q "This certificate is for" <<<"$r" || fail "S/MIME: someone else's certificate accepted: $r"
for u in "$USER1" "$USER2"; do j=$J1; [ "$u" = "$USER2" ] && j=$J2
  r=$(sj "$j" -X POST -d "$(up "$u" p12-pass)" "https://$HOST/app/api/a/$u/smime"); grep -q '"has":true' <<<"$r" || fail "S/MIME upload for $u: $r"; done
smsend() {   # $1 subject, $2 sign, $3 encrypt, $4 recipient
  sj "$J1" -X POST -d "{\"to\":[{\"email\":\"$4\",\"name\":\"\"}],\"cc\":[],\"bcc\":[],\"subject\":\"$1\",\"html\":\"<p>smime body $1</p>\",\"attachments\":[],\"sign\":$2,\"encrypt\":$3}" \
    "https://$HOST/app/api/a/$USER1/send"
}
r=$(smsend "sm-nocert" false true "nobody@$DOMAIN"); grep -q "No certificate for" <<<"$r" || fail "S/MIME: encrypted to an address without a certificate: $r"
r=$(smsend "sm-signed" true false "$USER2"); grep -q '"ok":true' <<<"$r" || fail "S/MIME signed send: $r"
r=$(smsend "sm-sealed" true true "$USER2"); grep -q '"ok":true' <<<"$r" || fail "S/MIME encrypted send: $r"
smread() {   # $1 subject -> message JSON as USER2 sees it
  local uid=""
  for _ in $(seq 30); do
    uid=$("${DC[@]}" exec -T dovecot doveadm search -u "$USER2" mailbox INBOX subject "$1" 2>/dev/null | awk '{print $2}' | tail -1)
    [ -n "$uid" ] && break; sleep 2
  done
  [ -n "$uid" ] || fail "S/MIME: '$1' did not arrive"
  sj "$J2" "https://$HOST/app/api/a/$USER2/message?folder=INBOX&uid=$uid&peek=1"
}
m=$(smread sm-signed)
python3 - "$m" <<'EOF2' || fail "S/MIME signed message as read: $(head -c 400 <<<"$m")"
import json, sys
m = json.loads(sys.argv[1]); sm = m.get("smime") or {}
assert sm.get("signed") and sm.get("valid") and sm.get("fromMatches"), sm
assert "smime body sm-signed" in (m.get("html") or ""), m.get("html")
assert not [a for a in m.get("attachments", []) if a["name"].endswith(".p7s")], m.get("attachments")
EOF2
# compose fonts: a named font from the editor's Font menu (with its fallbacks) arrives as chosen
r=$(sj "$J1" -X POST -d "{\"to\":[{\"email\":\"$USER2\",\"name\":\"\"}],\"cc\":[],\"bcc\":[],\"subject\":\"font-check\",\"html\":\"<p><font face='Comic Sans MS, Comic Neue, cursive'>font body</font> <span style='font-family: Palatino Linotype, Book Antiqua, Palatino, serif'>two</span></p>\",\"attachments\":[]}" \
  "https://$HOST/app/api/a/$USER1/send"); grep -q '"ok":true' <<<"$r" || fail "send with a font: $r"
m=$(smread font-check)
grep -q 'Comic Sans MS, Comic Neue, cursive' <<<"$m" && grep -q 'font-family: Palatino Linotype, Book Antiqua, Palatino, serif' <<<"$m" \
  || fail "the chosen fonts did not arrive: $(head -c 400 <<<"$m")"
echo "compose fonts ok"
raw=$("${DC[@]}" exec -T dovecot doveadm fetch -u "$USER2" text mailbox INBOX subject sm-sealed 2>/dev/null)
grep -qi "application/pkcs7-mime" <<<"$raw" || fail "S/MIME: the encrypted message is not pkcs7-mime"
grep -q "smime body sm-sealed" <<<"$raw" && fail "S/MIME: the encrypted message is readable on the server"
m=$(smread sm-sealed)
python3 - "$m" <<'EOF2' || fail "S/MIME encrypted message as read: $(head -c 400 <<<"$m")"
import json, sys
m = json.loads(sys.argv[1]); sm = m.get("smime") or {}
assert sm.get("encrypted") and sm.get("signed") and sm.get("valid"), sm
assert "smime body sm-sealed" in (m.get("html") or ""), m.get("html")
EOF2
# the sender can read their own Sent copy (encrypted to them too)
suid=$("${DC[@]}" exec -T dovecot doveadm search -u "$USER1" mailbox Sent subject sm-sealed 2>/dev/null | awk '{print $2}' | tail -1)
sj "$J1" "https://$HOST/app/api/a/$USER1/message?folder=Sent&uid=$suid&peek=1" | grep -q "smime body sm-sealed" || fail "S/MIME: the sender cannot read their encrypted Sent copy"
sj "$J2" -X DELETE "https://$HOST/app/api/a/$USER2/smime" | grep -q '"ok":true' || fail "S/MIME: remove certificate"
sj "$J2" "https://$HOST/app/api/a/$USER2/message?folder=INBOX&uid=$("${DC[@]}" exec -T dovecot doveadm search -u "$USER2" mailbox INBOX subject sm-sealed | awk '{print $2}' | tail -1)&peek=1" \
  | grep -q "not set up here" || fail "S/MIME: encrypted message without the certificate"
sj "$J1" -X DELETE "https://$HOST/app/api/a/$USER1/smime" >/dev/null
rm -rf "$SM"
echo "smime ok"

echo "== guard"
"${DC[@]}" exec -T guard fail2ban-client status | grep 'postfix, dovecot' >/dev/null || "${DC[@]}" exec -T guard fail2ban-client status | grep 'dovecot' >/dev/null || fail "fail2ban jails"
"${DC[@]}" exec -T guard fail2ban-client set dovecot banip 203.0.113.9 >/dev/null
sleep 2
"${DC[@]}" exec -T guard nft list ruleset | grep '203.0.113.9' >/dev/null || fail "ban not in nftables"
"${DC[@]}" exec -T guard nft list ruleset | grep 'hook prerouting' >/dev/null || fail "ban chain is not in prerouting"
[ "$(sql_q "SELECT COUNT(*) FROM fail2ban.banned WHERE ip='203.0.113.9'")" = 1 ] || fail "ban not recorded in the database"
"${DC[@]}" exec -T guard fail2ban-client set dovecot unbanip 203.0.113.9 >/dev/null
echo "guard ok"

echo "== backups from the panel, restore from the wizard (panel -> controller -> gencore-backup)"
job_wait() {   # until the background job ends; prints its JSON
  local j _
  for _ in $(seq 120); do j=$(ctl backup job); grep '"state":"running"' >/dev/null <<<"$j" || { echo "$j"; return; }; sleep 2; done
  echo "$j"
}
ctl backup start create | grep '"ok":true' >/dev/null || fail "panel: backup did not start"
j=$(job_wait); grep '"state":"ok"' >/dev/null <<<"$j" || fail "panel backup: $j"
name=$(sed -n 's/.*"file":"\([^"]*\)".*/\1/p' <<<"$j")
ctl backup list | grep "$name" >/dev/null || fail "backup not listed"
"${DC[@]}" exec -T panel test -r "/var/backups/gencore/$name" || fail "panel cannot read the backup for download"
ctl backup start verify "$name" >/dev/null; j=$(job_wait)
grep '"state":"ok"' >/dev/null <<<"$j" && grep '"messages":[1-9]' >/dev/null <<<"$j" || fail "backup test: $j"
sql "INSERT INTO domain (domain, transport, active, created) VALUES ('later.test', 'lmtp:unix:private/dovecot-lmtp', 1, NOW())"
ctl backup start restore "$name" "wrong-passphrase" >/dev/null; j=$(job_wait)
grep '"state":"failed"' >/dev/null <<<"$j" || fail "restore accepted a wrong passphrase: $j"
[ "$(sql_q "SELECT COUNT(*) FROM vmail.domain WHERE domain='later.test'")" = 1 ] || fail "a refused restore changed data"
ctl backup start restore "$name" "$(cat backup.passphrase)" >/dev/null; j=$(job_wait)
grep '"state":"ok"' >/dev/null <<<"$j" || fail "wizard restore: $j"
[ "$(sql_q "SELECT COUNT(*) FROM vmail.domain WHERE domain='later.test'")" = 0 ] || fail "restore did not bring back the backup's data"
for _ in $(seq 60); do
  bad=$("${DC[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
  [ -z "$bad" ] && break; sleep 3
done
[ -z "$bad" ] || fail "services after the wizard restore: $bad"
n=$("${DC[@]}" exec -T dovecot doveadm -f flow mailbox status -u "$USER2" messages INBOX | sed 's/.*messages=//')
[ "${n:-0}" -ge 1 ] || fail "mail lost in the wizard restore (INBOX messages: $n)"
[ "$(code -X POST -H 'X-ZM: 1' -H 'Content-Type: application/json' -d "{\"email\":\"$USER1\",\"password\":\"$PASS\",\"remember\":false}" "https://$HOST/app/api/login")" = 200 ] || fail "webmail sign-in after the wizard restore"
echo "panel backup and wizard restore ok"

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
# the volumes the restore made must belong to the Compose project, or "down -v" would leave the mail behind
[ "$(docker volume inspect "${GENCORE_PROJECT}_vmail" --format '{{index .Labels "com.docker.compose.project"}}')" = "$GENCORE_PROJECT" ] \
  || fail "the restored mail volume does not belong to the Compose project (down -v would keep it)"
echo "restore ok"
if [ "${KEEP:-0}" != 1 ]; then
  SMOKE_VER=$(cat ../VERSION)
  echo "== uninstall"
  docker rm -f gencore-smoke-ldap gencore-smoke-idp >/dev/null 2>&1 || true
  out=$(../gencore uninstall --yes 2>&1) || fail "uninstall: $out"
  grep -q 'removed    .* containers' <<<"$out" && grep -q 'removed    .* data volumes' <<<"$out" && grep -q 'removed    .* images' <<<"$out" || fail "uninstall did not remove everything: $out"
  [ -z "$(docker ps -aq --filter label=com.docker.compose.project=gencore-smoke)" ] || fail "uninstall left containers"
  [ -z "$(docker volume ls -q --filter name=^gencore-smoke_)" ] || fail "uninstall left volumes"
  [ -z "$(docker image ls -q 'gencore/*')" ] || fail "uninstall left GenCore images"
  [ ! -e .env ] && [ ! -e backup.passphrase ] || fail "uninstall left the settings"
  out=$(../gencore uninstall --yes 2>&1) || fail "a second uninstall failed: $out"
  grep -q 'Nothing of GenCore was found' <<<"$out" || fail "a second uninstall did not report that nothing was left"
  echo "uninstall ok"

  echo "== release tar (D-12): no development files, builds its images here, update = extract over + ./gencore update"
  PKD=$(mktemp -d)
  ../tools/make-release.sh "$SMOKE_VER" owner/repo "$PKD/dist" || fail "make-release"
  tarball="$PKD/dist/gencore-mail-$SMOKE_VER.tar.gz"
  (cd "$PKD/dist" && sha256sum -c --quiet "gencore-mail-$SMOKE_VER.tar.gz.sha256") || fail "package checksum"
  tar -tzf "$tarball" | grep -E '/(tools|\.github|\.git)/|/node_modules/|/dist/|TASKS|ROADMAP|CLAUDE|screens' && fail "the release tar has development files"
  tar -xzf "$tarball" -C "$PKD"
  PK=$PKD/gencore-mail-$SMOKE_VER
  [ ! -e "$PK/.git" ] && [ -f "$PK/docker/Dockerfile" ] || fail "package layout"
  DCP=(docker compose -f "$PK/docker/compose.yml" --project-directory "$PK/docker" -p gencore-smoke)
  (cd "$PK" && ./gencore install --yes --clamav no --domain "$DOMAIN") || fail "install from the release package"
  ! grep -q "^GENCORE_IMAGE_PREFIX=.*/" "$PK/docker/.env" || fail "the package install points at a registry"
  [ -n "$(docker image ls -q "gencore/web:$SMOKE_VER")" ] || fail "the package install did not build its images"
  for _ in $(seq 90); do
    bad=$("${DCP[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
    [ -z "$bad" ] && break; sleep 5
  done
  [ -z "$bad" ] || fail "package install: services not ready: $bad"
  [ "$(code -L "https://$HOST/admin")" = 200 ] && [ "$(code "https://$HOST/app/")" = 200 ] || fail "package install: panel or webmail not served"
  # a new version extracted somewhere else: update there finds the running install and takes over its settings,
  # passphrase and backups (mail and data are in Docker volumes)
  (cd "$PK" && ./gencore backup >/dev/null) || fail "backup before the update"
  bk=$("${DCP[@]}" exec -T controller ls /var/backups/gencore | grep -m1 '\.gpg$' | tr -d '\r'); [ -n "$bk" ] || fail "no backup file made"
  NEWD=$(mktemp -d); tar -xzf "$tarball" -C "$NEWD"; PK2=$NEWD/gencore-mail-$SMOKE_VER
  (cd "$PK2" && ./gencore update --from /nonexistent >/dev/null 2>&1) && fail "update took a folder that does not exist"
  [ ! -e "$PK2/docker/.env" ] || fail "a refused update left settings behind"
  out=$(cd "$PK2" && ./gencore update 2>&1) || fail "update from a new folder: $out"
  grep -q "taking over the install in $PK" <<<"$out" && grep -q "updated to $SMOKE_VER" <<<"$out" || fail "update from a new folder: $out"
  # the same settings (without root, update adds GENCORE_BACKUP_DIR pointing at the old backups) and passphrase
  diff <(grep -v '^GENCORE_BACKUP_DIR=' "$PK/docker/.env") <(grep -v '^GENCORE_BACKUP_DIR=' "$PK2/docker/.env") >/dev/null \
    && cmp -s "$PK/docker/backup.passphrase" "$PK2/docker/backup.passphrase" || fail "settings or passphrase not taken over"
  # moved as root; without root the folder (made by a container as root) stays put and the new settings point to it
  if [ "$(id -u)" = 0 ]; then [ -e "$PK2/backups" ] && [ ! -e "$PK/backups" ] || fail "backups not moved to the new folder"
  else grep -q "^GENCORE_BACKUP_DIR=$PK/backups$" "$PK2/docker/.env" && grep -q "KEEP $PK/backups" <<<"$out" || fail "backups neither moved nor pointed to: $out"; fi
  DCP=(docker compose -f "$PK2/docker/compose.yml" --project-directory "$PK2/docker" -p gencore-smoke)
  "${DCP[@]}" exec -T controller ls /var/backups/gencore | grep -qF "$bk" || fail "the backup is not reachable after the update from a new folder"
  [ "$(docker inspect gencore-smoke-web-1 --format '{{index .Config.Labels "com.docker.compose.project.working_dir"}}')" = "$PK2/docker" ] || fail "the stack does not run from the new folder"
  [ "$(code -L "https://$HOST/admin")" = 200 ] || fail "panel not served after the update from a new folder"
  out=$(cd "$PK2" && ./gencore update --from "$PK" 2>&1) && fail "--from accepted although this folder has its settings: $out"
  [ "$(id -u)" = 0 ] && rm -rf "$PK"; PK=$PK2
  out=$(cd "$PK" && ./gencore uninstall --yes 2>&1) || fail "uninstall from the package: $out"
  [ -z "$(docker ps -aq --filter label=com.docker.compose.project=gencore-smoke)" ] && [ -z "$(docker image ls -q 'gencore/*')" ] || fail "package uninstall left containers or images: $out"
  rm -rf "$PKD" "$NEWD" 2>/dev/null || true   # without root, files the containers made as root stay in /tmp
  echo "release package ok"
fi
echo "ALL CHECKS PASSED"
