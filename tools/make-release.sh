#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Customer release package (roadmap D-12): only what a customer needs to install, run and update GenCore Mail from
# the published images. No source, tests, tools, CI, dev docs, screenshots or legacy files.
#   tools/make-release.sh VERSION IMAGE_PREFIX REPO OUTDIR
#   e.g. tools/make-release.sh 0.2.0 ghcr.io/owner/gencore owner/repo dist
# Writes OUTDIR/gencore-mail-VERSION.tar.gz and .sha256. Fails if anything outside the allow-list gets in.
set -euo pipefail
[ $# -eq 4 ] || { sed -n '3,8p' "$0"; exit 2; }
VER=$1 PREFIX=$2 REPO=$3 OUT=$4
[[ "$VER" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "not a version: $VER" >&2; exit 2; }
[[ "$PREFIX" == */* && "$PREFIX" =~ ^[a-z0-9.:/_-]+$ ]] || { echo "not an image prefix (registry/owner/name): $PREFIX" >&2; exit 2; }
[[ "$REPO" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo "not a GitHub owner/repo: $REPO" >&2; exit 2; }
SRC=$(cd "$(dirname "$0")/.." && pwd)
NAME=gencore-mail-$VER
mkdir -p "$OUT"; OUT=$(cd "$OUT" && pwd)
WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
P=$WORK/$NAME

# what goes in (the allow-list)
FILES=(gencore LICENSE docker/compose.yml docker/.env.example docker/defaults.env
       docs/INSTALL.md docs/SCALING.md docs/guide/index.md docs/guide/admin.md docs/guide/user.md
       docs/guide/troubleshooting.md docs/guide/upgrade.md)
for f in "${FILES[@]}"; do install -D -m "$( [ -x "$SRC/$f" ] && echo 755 || echo 644)" "$SRC/$f" "$P/$f"; done
install -m 644 "$SRC/docs/release/README.md" "$P/README.md"
echo "$VER" > "$P/VERSION"
printf '# Where this package gets its images and its updates (./gencore install / update).\nGENCORE_IMAGE_PREFIX=%s\nGENCORE_REPO=%s\n' \
  "$PREFIX" "$REPO" > "$P/RELEASE"

# compose without the build sections: a package only runs published images
python3 - "$P/docker/compose.yml" <<'EOF'
import re, sys
p = sys.argv[1]; s = open(p).read()
s = re.sub(r"\nx-build: &build\n(?:  .*\n)+", "\n", s)
s = re.sub(r"\n    build: \{[^}]*\}", "", s)
assert "build" not in re.sub(r"#.*", "", s), "a build section is left in compose.yml"
open(p, "w").write(s)
EOF

# links to dev documents that are not shipped point to the repository at this release
python3 - "$P" "https://github.com/$REPO/blob/v$VER" <<'EOF'
import os, re, sys
root, base = sys.argv[1], sys.argv[2]
for d, _, fs in os.walk(root):
    for f in fs:
        if not f.endswith(".md"):
            continue
        p = os.path.join(d, f)
        s = open(p).read()
        def fix(m):
            target, frag = m.group(1), m.group(2) or ""
            if re.match(r"^[a-z]+:|^#", target) or os.path.exists(os.path.normpath(os.path.join(d, target))):
                return m.group(0)
            if f == "README.md" and d == root:
                return m.group(0)        # the package README only links to shipped files (checked below)
            return "](%s/%s%s)" % (base, os.path.relpath(os.path.normpath(os.path.join(d, target)), root), frag)
        s = re.sub(r"\]\(([^)#\s]+)(#[^)\s]*)?\)", fix, s)
        open(p, "w").write(s)
EOF

# checks: nothing outside the allow-list, no secrets, no build files, CLI works from the package
extra=$(cd "$P" && find . -type f | sed 's|^\./||' | sort | grep -vxF -f <(printf '%s\n' "${FILES[@]}" README.md VERSION RELEASE) || true)
[ -z "$extra" ] || { echo "not on the allow-list: $extra" >&2; exit 1; }
! grep -rlE '__PLACEHOLDER__|BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY' "$P" --exclude=.env.example || { echo "secret-looking content in the package" >&2; exit 1; }
missing=$(cd "$P" && grep -o '](\([^)#: ]*\))' README.md | sed 's/^](\(.*\))$/\1/' | while read -r l; do [ -e "$l" ] || echo "$l"; done)
[ -z "$missing" ] || { echo "README links to files not in the package: $missing" >&2; exit 1; }
bash -n "$P/gencore"
(cd "$P" && ./gencore help >/dev/null 2>&1 || [ $? = 2 ])

tar -C "$WORK" --owner=0 --group=0 --sort=name --mtime="@${SOURCE_DATE_EPOCH:-$(git -C "$SRC" log -1 --format=%ct 2>/dev/null || date +%s)}" \
  -czf "$OUT/$NAME.tar.gz" "$NAME"
(cd "$OUT" && sha256sum "$NAME.tar.gz" > "$NAME.tar.gz.sha256")
echo "$OUT/$NAME.tar.gz ($(du -h "$OUT/$NAME.tar.gz" | cut -f1)), $(tar -tzf "$OUT/$NAME.tar.gz" | grep -vc '/$') files"
