# SPDX-License-Identifier: GPL-3.0-or-later
# shellcheck shell=bash
# Shared by every GenCore image's entrypoint: render config templates, wait for other services, trust the local
# certificate while it is self-signed. Sourced, not run.
set -euo pipefail
TEMPLATES=/usr/share/gencore/config
DEFAULTS=/usr/share/gencore/docker-defaults.env

# HOSTNAME is the container's own name inside Docker, so the mail host name travels as MAIL_HOSTNAME
export HOSTNAME="${MAIL_HOSTNAME:?MAIL_HOSTNAME is not set}"
export PRIMARY_DOMAIN="${PRIMARY_DOMAIN:-${MAIL_HOSTNAME#*.}}"
export ADMIN_EMAIL="${ADMIN_EMAIL:-postmaster@$PRIMARY_DOMAIN}"
export MAIL_DOMAINS="${MAIL_DOMAINS:-$PRIMARY_DOMAIN}"

# container defaults into the shell too (TLS_CERT, ...); a value set in the environment wins
while IFS='=' read -r k v; do
  case "$k" in ''|\#*) continue;; esac
  [ -n "${!k+x}" ] || export "$k=$v"
done < "$DEFAULTS"

log() { echo "[${GENCORE_SERVICE:-$(basename "$0")}] $*" >&2; }

# render SRC DST [MODE]: a template file or folder from the image's copy of config/
render() {
  local src=$TEMPLATES/$1 dst=$2 mode=${3:-}
  if [ -n "$mode" ]; then gencore-render --defaults "$DEFAULTS" --mode "$mode" "$src" "$dst"
  else gencore-render --defaults "$DEFAULTS" "$src" "$dst"; fi
}

# wait_for HOST PORT [SECONDS]
wait_for() {
  local host=$1 port=$2 t=${3:-120} i
  for ((i = 0; i < t; i++)); do
    if (exec 3<>"/dev/tcp/$host/$port") 2>/dev/null; then return 0; fi
    sleep 1
  done
  log "gave up waiting for $host:$port"; return 1
}

# wait_file PATH [SECONDS]
wait_file() {
  local f=$1 t=${2:-180} i
  for ((i = 0; i < t; i++)); do [ -s "$f" ] && return 0; sleep 1; done
  log "gave up waiting for $f"; return 1
}

# A self-signed certificate (first start, before ACME) must be trusted by services that connect to each other
# over TLS (webmail and Radicale log in to Dovecot over IMAPS).
trust_local_cert() {
  local c=$TLS_CERT
  wait_file "$c"
  if [ "$(openssl x509 -in "$c" -noout -issuer -nameopt RFC2253 | cut -d= -f2-)" = "$(openssl x509 -in "$c" -noout -subject -nameopt RFC2253 | cut -d= -f2-)" ]; then
    cp "$c" /usr/local/share/ca-certificates/gencore-local.crt
    update-ca-certificates >/dev/null 2>&1 || true
  fi
}
