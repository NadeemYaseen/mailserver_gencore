#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Lint everything in the repo. Used by CI (.github/workflows/ci.yml) and locally before a commit.
# Tools that are not installed are skipped locally with a note; CI installs all of them.
#   tools/lint.sh            run all checks
set -euo pipefail
cd "$(dirname "$0")/.."

fail=0
note() { printf '\n== %s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }

# Script files without an extension are classified by their #! line.
mapfile -t PY < <( { git ls-files '*.py'; for f in $(git ls-files config/sbin); do head -1 "$f" | grep -q python && echo "$f"; done; } | sort -u)
mapfile -t SH < <( { git ls-files '*.sh'; for f in $(git ls-files config/sbin); do head -1 "$f" | grep -qE 'bash|/sh' && echo "$f"; done; } | sort -u)
mapfile -t PHP < <(git ls-files '*.php' '*.php.example' | grep -v '^panel/vendor/')

note "PHP syntax (${#PHP[@]} files)"
if have php; then
  for f in "${PHP[@]}"; do php -l "$f" >/dev/null 2>&1 || { php -l "$f"; fail=1; }; done
else echo "php not installed, skipped"; fi

note "Python syntax (${#PY[@]} files)"
for f in "${PY[@]}"; do
  python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read(), sys.argv[1])' "$f" || fail=1
done

note "ruff (errors only)"
if have ruff; then
  # E9 syntax, F63/F7 invalid comparisons and statements, F82 undefined names
  ruff check --no-cache --select E9,F63,F7,F82 "${PY[@]}" || fail=1
else echo "ruff not installed, skipped"; fi

note "shellcheck (${#SH[@]} files, errors only)"
if have shellcheck; then
  shellcheck -S error "${SH[@]}" || fail=1
else
  for f in "${SH[@]}"; do bash -n "$f" || fail=1; done; echo "shellcheck not installed, ran bash -n"
fi

note "New webmail (webmail/next): TypeScript"
if [ -d webmail/next/node_modules ]; then
  (cd webmail/next && npx --no-install tsc --noEmit) || fail=1
  echo ok
else echo "node_modules missing (cd webmail/next && npm ci), skipped"; fi

note "Leftover redaction markers"
if git grep -nE '__CHANGE_ME__"|password=__' -- ':!*.example' ':!tools/lint.sh'; then fail=1; else echo ok; fi

note "Real config files must not be tracked"
if git ls-files | grep -E '(^|/)(config\.php|ext-config\.php|sec-config\.php|f2b-config\.php|config\.ini|alerts\.cnf|\.gencore-[a-z-]+)$'; then fail=1; else echo ok; fi

note "Webmail translations (S-07; a warning only: English shows where a text is missing)"
if python3 tools/i18n-keys.py >/tmp/gencore-i18n.$$ 2>&1; then head -2 /tmp/gencore-i18n.$$; else echo "WARNING: untranslated texts:"; cat /tmp/gencore-i18n.$$; fi
rm -f /tmp/gencore-i18n.$$

[ $fail -eq 0 ] && printf '\nall checks passed\n' || printf '\nSOME CHECKS FAILED\n'
exit $fail
