#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Release tar (roadmap D-12): the repository without what is only for development (.git, CLAUDE.md, tools, tests, CI,
# dev docs, screenshots, untracked files). Customers install and update it like a checkout: ./gencore install, and for
# a new version extract the new tar over the same folder and run ./gencore update (images are built on the server).
#   tools/make-release.sh VERSION REPO OUTDIR      e.g. tools/make-release.sh 0.2.0 owner/repo dist
# Writes OUTDIR/gencore-mail-VERSION.tar.gz and .sha256. Fails if anything outside the allow-list gets in.
set -euo pipefail
[ $# -eq 3 ] || { sed -n '3,7p' "$0"; exit 2; }
VER=$1 REPO=$2 OUT=$3
[[ "$VER" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "not a version: $VER" >&2; exit 2; }
[[ "$REPO" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo "not a GitHub owner/repo: $REPO" >&2; exit 2; }
SRC=$(cd "$(dirname "$0")/.." && pwd)
NAME=gencore-mail-$VER
mkdir -p "$OUT"; OUT=$(cd "$OUT" && pwd)
WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
P=$WORK/$NAME

# the allow-list: the CLI, what the Docker build copies (docker/Dockerfile), and the customer documents
SHIP=(gencore LICENSE config docker panel webmail/server webmail/next
      docs/INSTALL.md docs/SCALING.md docs/guide)
mkdir -p "$P"
git -C "$SRC" ls-files -z -- "${SHIP[@]}" | (cd "$SRC" && xargs -0 cp --parents -t "$P")
install -m 644 "$SRC/docs/release/README.md" "$P/README.md"
echo "$VER" > "$P/VERSION"

# links to dev documents that are not shipped point to the repository at this release
python3 - "$P" "https://github.com/$REPO/blob/v$VER" <<'EOF'
import os, re, sys
root, base = sys.argv[1], sys.argv[2]
for d, _, fs in os.walk(os.path.join(root, "docs")):
    for f in fs:
        if not f.endswith(".md"):
            continue
        p = os.path.join(d, f)
        s = open(p).read()
        def fix(m):
            target, frag = m.group(1), m.group(2) or ""
            if re.match(r"^[a-z]+:|^#", target) or os.path.exists(os.path.normpath(os.path.join(d, target))):
                return m.group(0)
            return "](%s/%s%s)" % (base, os.path.relpath(os.path.normpath(os.path.join(d, target)), root), frag)
        open(p, "w").write(re.sub(r"\]\(([^)#\s]+)(#[^)\s]*)?\)", fix, s))
EOF

# checks: only allow-listed paths, nothing a customer should not get, the README's links resolve, the CLI parses
extra=$(cd "$P" && find . -type f | sed 's|^\./||' | grep -vE "^(README\.md|VERSION|gencore|LICENSE|config/|docker/|panel/|webmail/(server|next)/|docs/(INSTALL\.md|SCALING\.md|guide/))" || true)
[ -z "$extra" ] || { echo "not on the allow-list: $extra" >&2; exit 1; }
bad=$(cd "$P" && find . \( -name node_modules -o -name dist -o -name '__pycache__' -o -name '.env' -o -name 'backup.passphrase' -o -name '*.bak*' \) | head -5)
[ -z "$bad" ] || { echo "does not belong in a package: $bad" >&2; exit 1; }
missing=$(cd "$P" && grep -o '](\([^)#: ]*\))' README.md | sed 's/^](\(.*\))$/\1/' | while read -r l; do [ -e "$l" ] || echo "$l"; done)
[ -z "$missing" ] || { echo "README links to files not in the package: $missing" >&2; exit 1; }
# no test-phase leftovers: the webmail has one address (/app/); /app-next only in the redirect and its compatibility code
stray=$(cd "$P" && grep -rlI 'app-next' . | sed 's|^\./||' | grep -vxE 'config/nginx/templates/zcom-mail\.tmpl|webmail/server/zcommail/main\.py|config/sql/migrations/0023-webmail-address\.sql' || true)
[ -z "$stray" ] || { echo "mentions the test address /app-next: $stray" >&2; exit 1; }
bash -n "$P/gencore"

tar -C "$WORK" --owner=0 --group=0 --sort=name --mtime="@${SOURCE_DATE_EPOCH:-$(git -C "$SRC" log -1 --format=%ct 2>/dev/null || date +%s)}" \
  -czf "$OUT/$NAME.tar.gz" "$NAME"
(cd "$OUT" && sha256sum "$NAME.tar.gz" > "$NAME.tar.gz.sha256")
echo "$OUT/$NAME.tar.gz ($(du -h "$OUT/$NAME.tar.gz" | cut -f1)), $(tar -tzf "$OUT/$NAME.tar.gz" | grep -vc '/$') files"
