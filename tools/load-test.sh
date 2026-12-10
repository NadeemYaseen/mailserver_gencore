#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Load test of the Docker stack (roadmap G-02), for CI or a test machine. Never on a production host: it publishes
# the mail ports and deletes its volumes at the end.
#   tools/load-test.sh [MAILBOXES] [USERS] [SECONDS]        defaults: 2000 500 300
# Installs a stack, creates MAILBOXES mailboxes with three messages each, signs USERS of them in to the webmail (inside
# the webmail container: nginx allows 10 sign-ins a minute per address, and the test comes from one address), then
# runs tools/load-test.py: every user reads mail like a person, keeps the live-update stream open and sends now and
# then. Meanwhile it samples container CPU/memory and the IMAP connection count. Fails on more than 1 % errors, a
# p95 over 2 s, an unhealthy service, or mail not delivered afterwards.
#   KEEP=1  leave the stack running.   WEBMAIL_WORKERS=N, IMAP_PROCESS_LIMIT=N ...: written to docker/.env.
set -euo pipefail
N=${1:-2000} USERS=${2:-500} SECS=${3:-300}
[[ "$N" =~ ^[0-9]+$ && "$USERS" =~ ^[0-9]+$ && "$SECS" =~ ^[0-9]+$ && "$USERS" -le "$N" && "$N" -ge 2 ]] || { echo "usage: $0 [MAILBOXES] [USERS<=MAILBOXES] [SECONDS]" >&2; exit 2; }
cd "$(dirname "$0")/../docker"
DC=(docker compose -p gencore-load)
DOMAIN=load.test HOST=mail.load.test
PASS=$(openssl rand -hex 12)
OUT=${LOAD_OUT:-$(mktemp -d)}; mkdir -p "$OUT"
fail() { echo "FAIL: $*" >&2; "${DC[@]}" ps -a >&2 || true; "${DC[@]}" logs --tail 40 webmail dovecot >&2 || true; exit 1; }
cleanup() { [ "${KEEP:-0}" = 1 ] || { "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; rm -f .env backup.passphrase; }; }
trap cleanup EXIT
[ -e .env ] && { echo "docker/.env exists: this checkout has an install; use a clean checkout" >&2; exit 2; }

export GENCORE_PROJECT=gencore-load GENCORE_BACKUP_PASSPHRASE
GENCORE_BACKUP_PASSPHRASE=$(openssl rand -hex 24)
echo "== install"
../gencore install --yes --hostname "$HOST" --domain "$DOMAIN" >/dev/null || fail "install"
for k in WEBMAIL_WORKERS IMAP_PROCESS_LIMIT LOGIN_PROCESSES DB_BUFFER_POOL DB_MAX_CONNECTIONS; do
  [ -n "${!k:-}" ] && { sed -i "/^$k=/d" .env; echo "$k=${!k}" >> .env; }
done
"${DC[@]}" up -d >/dev/null 2>&1
wait_healthy() {
  local bad=""
  for _ in $(seq "${1:-90}"); do
    bad=$("${DC[@]}" ps --format '{{.Service}} {{.State}} {{.Health}}' | awk '$2 != "running" || ($3 != "" && $3 != "healthy")' | grep -v '^init ' || true)
    [ -z "$bad" ] && return 0
    sleep 5
  done
  fail "services not ready: $bad"
}
wait_healthy
ROOTPW=$(grep '^DB_ROOT_PASSWORD=' .env | cut -d= -f2)
sql() { "${DC[@]}" exec -T -e MYSQL_PWD="$ROOTPW" mariadb mariadb -u root -N -B vmail; }

echo "== $N mailboxes, 3 messages each"
HASH=$("${DC[@]}" exec -T dovecot doveadm pw -s ARGON2ID -p "$PASS")
echo "INSERT IGNORE INTO domain (domain, transport, active, created) VALUES ('$DOMAIN', 'lmtp:unix:private/dovecot-lmtp', 1, NOW());" | sql
for ((s = 1; s <= N; s += 500)); do
  {
    printf 'INSERT INTO mailbox (username, password, name, language, mailboxformat, mailboxfolder, storagebasedirectory, storagenode, maildir, quota, domain, transport, created, modified, active) VALUES '
    for ((i = s; i < s + 500 && i <= N; i++)); do
      [ "$i" -gt "$s" ] && printf ','
      printf "('u%d@%s', '%s', 'User %d', 'en_US', 'maildir', 'Maildir', '/var/vmail', 'vmail1', '%s/u/%d/', 200, '%s', 'lmtp:unix:private/dovecot-lmtp', NOW(), NOW(), 1)" \
        "$i" "$DOMAIN" "$HASH" "$i" "$DOMAIN" "$i" "$DOMAIN"
    done
    printf ';\nINSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES '
    for ((i = s; i < s + 500 && i <= N; i++)); do
      [ "$i" -gt "$s" ] && printf ','
      printf "('u%d@%s', 'u%d@%s', '%s', '%s', 0, 1)" "$i" "$DOMAIN" "$i" "$DOMAIN" "$DOMAIN" "$DOMAIN"
    done
    printf ';\n'
  } | sql
done
[ "$(echo "SELECT COUNT(*) FROM mailbox WHERE domain = '$DOMAIN'" | sql)" = "$N" ] || fail "mailboxes not created"
t=$(date +%s)
# xargs gives each mailbox number to a small script as $0; three messages per mailbox, 8 at a time
# shellcheck disable=SC2016
seed='for k in 1 2 3; do printf "From: news@example.net\r\nTo: u$0@$D\r\nSubject: Seed message $k\r\nMessage-ID: <seed$0-$k@example.net>\r\n\r\nHello, this is message $k.\r\n" | doveadm save -u "u$0@$D" || exit 255; done'
# shellcheck disable=SC2016
seq 1 "$N" | "${DC[@]}" exec -T -e D="$DOMAIN" -e SEED="$seed" dovecot sh -c 'xargs -P 8 -n 1 sh -c "$SEED"' || fail "seeding mail"
echo "seeded in $(( $(date +%s) - t )) s"

echo "== $USERS webmail sign-ins"
seq 1 "$USERS" | sed "s/.*/u&@$DOMAIN/" | "${DC[@]}" exec -T -e LOAD_PASS="$PASS" webmail python3 -c '
import concurrent.futures, http.client, json, os, sys
pw = os.environ["LOAD_PASS"]
def login(email):
    c = http.client.HTTPConnection("127.0.0.1", 8095, timeout=60)
    c.request("POST", "/app/api/login", body=json.dumps({"email": email, "password": pw, "remember": False}),
              headers={"Content-Type": "application/json", "X-ZM": "1"})
    r = c.getresponse(); r.read()
    ck = [h.split(";", 1)[0] for k, h in r.getheaders() if k.lower() == "set-cookie"]
    return email, r.status, "; ".join(ck)
with concurrent.futures.ThreadPoolExecutor(8) as ex:
    for email, st, ck in ex.map(login, [l.strip() for l in sys.stdin if l.strip()]):
        if st == 200 and ck:
            print("%s\t%s" % (email, ck))
        else:
            print("sign-in failed: %s %s" % (email, st), file=sys.stderr)
' > "$OUT/cookies.tsv"
got=$(wc -l < "$OUT/cookies.tsv")
[ "$got" -ge $((USERS * 99 / 100)) ] || fail "only $got of $USERS sign-ins worked"
echo "$got signed in"

echo "== load: $USERS users for $SECS s (+60 s ramp)"
( while :; do
    {
      date +%s
      docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' 2>/dev/null | grep gencore-load || true
      echo "imap $("${DC[@]}" exec -T dovecot doveadm who -1 2>/dev/null | grep -c imap || true)"
    } >> "$OUT/samples.txt"
    sleep 20
  done ) &
SAMPLER=$!
set +e
python3 "$(dirname "$0")/../tools/load-test.py" --host "$HOST" --cookies "$OUT/cookies.tsv" --duration "$SECS" --ramp 60 --sse \
  --send-every 10 | tee "$OUT/result.txt"
rc=${PIPESTATUS[0]}
set -e
kill "$SAMPLER" 2>/dev/null || true

echo "== after the load"
wait_healthy 12
peak_imap=$(grep '^imap ' "$OUT/samples.txt" | awk '{print $2}' | sort -n | tail -1)
echo "peak IMAP connections: ${peak_imap:-?}"
echo "peak CPU / memory per container:"
grep 'gencore-load' "$OUT/samples.txt" | awk '{gsub("%","",$2); n=$1; if ($2+0 > cpu[n]+0) cpu[n]=$2; mem[n]=$3} END {for (n in cpu) printf "  %-32s %6.1f %%  %s\n", n, cpu[n], mem[n]}' | sort
# mail still flows: the queue drains and the last message reached its mailbox
for _ in $(seq 60); do
  q=$("${DC[@]}" exec -T postfix sh -c 'postqueue -j 2>/dev/null | wc -l' || echo 0)
  [ "${q:-0}" -eq 0 ] && break; sleep 5
done
[ "${q:-0}" -eq 0 ] || fail "mail queue did not drain after the load ($q waiting)"
sent=$("${DC[@]}" exec -T dovecot doveadm search -A mailbox INBOX subject "load test" 2>/dev/null | wc -l || true)
echo "load-test messages delivered: $sent"
[ "${sent:-0}" -gt 0 ] || fail "no load-test message was delivered"
[ "$rc" -eq 0 ] || fail "load test thresholds (see above)"
echo "results in $OUT"
