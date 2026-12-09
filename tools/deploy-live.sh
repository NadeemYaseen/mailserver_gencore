#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Deploy code from this repo to the bare-metal dev server (until Docker, roadmap v0.2), or check for drift.
#   tools/deploy-live.sh            --check: list files that differ between repo and live (changes nothing)
#   tools/deploy-live.sh --apply    copy changed files to live (backup first), validate, reload what changed
#   tools/deploy-live.sh --pull F   copy one live file back into the repo (for a hotfix made on the server)
#   tools/deploy-live.sh --webmail-next   build webmail/next and sync it to /opt/zcom-mail/web-next (backup first)
# Only code is deployed. Real configs (config.php, config.ini, *.cf ...) stay on the server: the repo holds
# *.example templates for them. Run as root on the server.
# HOLD="config/rspamd/*" tools/deploy-live.sh --apply   deploy everything except matching repo paths (e.g. files that
# would reload a core mail service: Claude asks the owner first), they stay listed by --check.
set -euo pipefail
cd "$(dirname "$0")/.."
MODE=${1:---check}

# repo path prefix -> live directory, and which files of it are deployed
MAP=(
  "panel/|/opt/www/email-admin/|*.php *.js *.css"
  "webmail/server/zcommail/|/opt/zcom-mail/server/zcommail/|*.py"
  "webmail/web/|/opt/zcom-mail/web/|help.html privacy.html"
  "config/sbin/|/usr/local/sbin/|*"
  "config/rspamd/lua.local.d/|/etc/rspamd/lua.local.d/|*.lua"
  "config/cron/|/etc/cron.d/|gencore-*"
  "config/python/|/usr/local/lib/python3.$(python3 -c 'import sys; print(sys.version_info[1])')/dist-packages/|*.py"
)

pairs() {   # prints "repo_file live_file" for every deployable file
  local m pre dst pats f p
  for m in "${MAP[@]}"; do
    IFS='|' read -r pre dst pats <<<"$m"
    while IFS= read -r f; do
      [ -n "$f" ] || continue
      set -f; for p in $pats; do
        # shellcheck disable=SC2053
        if [[ "${f#"$pre"}" == $p && "${f#"$pre"}" != */* ]]; then echo "$f ${dst}${f#"$pre"}"; break; fi
      done; set +f
    done < <(git ls-files "$pre")
  done
}

case "$MODE" in
  --check)
    n=0
    while read -r f l; do
      if [ ! -e "$l" ]; then echo "NEW    $f -> $l"; n=$((n + 1))
      elif ! cmp -s "$f" "$l"; then echo "DIFF   $f <-> $l"; n=$((n + 1)); fi
    done < <(pairs)
    echo "$n file(s) differ"; [ "$n" -eq 0 ];;

  --apply)
    [ "$(id -u)" -eq 0 ] || { echo "run as root" >&2; exit 1; }
    # a new file that is not in git would be skipped while the changed code that needs it is deployed
    untracked=$(for m in "${MAP[@]}"; do git ls-files --others --exclude-standard "${m%%|*}"; done)
    if [ -n "$untracked" ]; then echo "untracked files (git add them first):" >&2; echo "$untracked" >&2; exit 1; fi
    B=/root/deploy-backups/$(date +%F_%H%M%S); changed=()
    while read -r f l; do
      [ -e "$l" ] && cmp -s "$f" "$l" && continue
      # shellcheck disable=SC2053
      if [ -n "${HOLD:-}" ] && [[ "$f" == $HOLD ]]; then echo "held back: $f"; continue; fi
      changed+=("$f $l")
    done < <(pairs)
    [ ${#changed[@]} -gt 0 ] || { echo "nothing to deploy"; exit 0; }
    # validate the repo side before touching live
    for c in "${changed[@]}"; do f=${c%% *}
      case "$f" in
        *.php) php -l "$f" >/dev/null ;;
        *.py) python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read())' "$f" ;;
        config/sbin/*) if head -1 "$f" | grep -q python; then python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read())' "$f"; else bash -n "$f"; fi ;;
      esac
    done
    mkdir -p "$B"; chmod 700 "$B"
    reload_rspamd=0; restart_webmail=0; restart_controller=0
    for c in "${changed[@]}"; do f=${c%% *}; l=${c#* }
      if [ -e "$l" ]; then
        cp -p "$l" "$B/$(echo "$l" | tr / _)"
        cp "$f" "$l.deploy-new"; chmod --reference="$l" "$l.deploy-new"; chown --reference="$l" "$l.deploy-new"
      else
        cp "$f" "$l.deploy-new"
        case "$f" in config/sbin/*) chmod 755 "$l.deploy-new";; *) chmod 644 "$l.deploy-new";; esac
      fi
      mv "$l.deploy-new" "$l"; echo "deployed $l"
      case "$f" in config/rspamd/*) reload_rspamd=1;; webmail/server/*|config/python/*) restart_webmail=1;; config/sbin/gencore-controller) restart_controller=1;; esac
    done
    if [ $reload_rspamd -eq 1 ]; then rspamadm configtest >/dev/null && systemctl reload rspamd && echo "rspamd reloaded"; fi
    if [ $restart_webmail -eq 1 ]; then systemctl restart zcom-mail zcom-mail-push && echo "webmail restarted"; fi
    if [ $restart_controller -eq 1 ]; then systemctl restart gencore-controller && echo "controller restarted (new helper allow-list)"; fi
    echo "backup of replaced files: $B";;

  --pull)
    want=${2:?usage: --pull <live-file>}
    while read -r f l; do
      if [ "$l" = "$want" ]; then cp "$l" "$f"; echo "copied $l -> $f (review with git diff)"; exit 0; fi
    done < <(pairs)
    echo "$want is not a deployed file" >&2; exit 1;;

  --webmail-next)
    [ "$(id -u)" -eq 0 ] || { echo "run as root" >&2; exit 1; }
    dst=/opt/zcom-mail/web-next
    (cd webmail/next && npm ci --ignore-scripts --no-audit --no-fund >/dev/null && npm run build >/dev/null)
    [ -s webmail/next/dist/index.html ] || { echo "build produced no index.html" >&2; exit 1; }
    if [ -d "$dst" ]; then B=/root/deploy-backups/$(date +%F_%H%M%S); mkdir -p "$B"; chmod 700 "$B"; tar -C /opt/zcom-mail -czf "$B/web-next.tgz" web-next; echo "backup: $B/web-next.tgz"; fi
    mkdir -p "$dst"
    # assets first (hashed names, new ones must exist before index.html points at them), old ones removed last
    rsync -r --chmod=D755,F644 --exclude index.html webmail/next/dist/ "$dst/"
    install -m 644 webmail/next/dist/index.html "$dst/index.html"
    rsync -r --delete --chmod=D755,F644 webmail/next/dist/ "$dst/"
    chown -R root:root "$dst"
    echo "deployed webmail/next to $dst ($(find "$dst" -type f | wc -l) files)";;

  *) sed -n '3,9p' "$0"; exit 2;;
esac
