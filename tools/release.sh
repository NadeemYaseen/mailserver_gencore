#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Cut a release: tools/release.sh <version>   e.g. tools/release.sh 0.1.0
# Needs: clean tree on main, a "## [<version>]" section in CHANGELOG.md, lint passing.
# Writes VERSION, tags v<version>, pushes, and creates the GitHub release with the changelog section as notes.
set -euo pipefail
cd "$(dirname "$0")/.."
V=${1:-}
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "usage: $0 <semver>" >&2; exit 2; }
[ "$(git branch --show-current)" = main ] || { echo "not on main" >&2; exit 1; }
[ -z "$(git status --porcelain)" ] || { echo "working tree not clean" >&2; exit 1; }
git rev-parse -q --verify "refs/tags/v$V" >/dev/null && { echo "tag v$V exists" >&2; exit 1; }
NOTES=$(awk -v v="$V" '$0 ~ "^## \\[" v "\\]" {on=1; next} /^## \[/ {on=0} on' CHANGELOG.md)
[ -n "$(echo "$NOTES" | tr -d '[:space:]')" ] || { echo "CHANGELOG.md has no '## [$V]' section" >&2; exit 1; }
tools/lint.sh >/dev/null || { echo "lint failed (run tools/lint.sh)" >&2; exit 1; }
[ -x tools/leak-check.sh ] && tools/leak-check.sh >/dev/null
echo "$V" > VERSION
sed -i "0,/\"version\": \"[^\"]*\"/s//\"version\": \"$V\"/" webmail/next/package.json
python3 - "$V" <<'EOF2'
import json, sys
p = "webmail/next/package-lock.json"; d = json.load(open(p))
d["version"] = sys.argv[1]; d["packages"][""]["version"] = sys.argv[1]
open(p, "w").write(json.dumps(d, indent=2) + "\n")
EOF2
git commit -qm "Release $V" VERSION webmail/next/package.json webmail/next/package-lock.json
git tag -a "v$V" -m "GenCore Mail $V"
git push -q origin main "v$V"
if [[ "$V" == *-* ]]; then pre=--prerelease; else pre=; fi
gh release create "v$V" --title "GenCore Mail $V" --notes "$NOTES" $pre --verify-tag
echo "released v$V"
