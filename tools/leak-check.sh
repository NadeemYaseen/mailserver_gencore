#!/bin/bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Leak check before a commit, on the server that holds the real secrets: every value from the
# secret files must be absent from the tracked and staged files. Prints key names only, never values.
#   tools/leak-check.sh [secret-file ...]   (default: /root/.gencore-secrets /root/.gencore-demo /root/.gencore-backup-passphrase)
set -euo pipefail
cd "$(dirname "$0")/.."
FILES=("$@"); [ ${#FILES[@]} -gt 0 ] || FILES=(/root/.gencore-secrets /root/.gencore-demo /root/.gencore-backup-passphrase)
# values that are public by design
PUBLIC_KEYS='^(DEMO_USER)$'

checked=0; hits=0
for sf in "${FILES[@]}"; do
  [ -r "$sf" ] || continue
  while IFS= read -r line; do
    [[ "$line" =~ ^[[:space:]]*(#|$) ]] && continue
    if [[ "$line" == *=* ]]; then key=${line%%=*}; val=${line#*=}; else key=$(basename "$sf"); val=$line; fi
    val=${val%\"}; val=${val#\"}; val=${val%\'}; val=${val#\'}
    [[ "$key" =~ $PUBLIC_KEYS ]] && continue
    [ ${#val} -ge 8 ] || continue
    checked=$((checked + 1))
    if where=$(git grep -lF --cached -- "$val" 2>/dev/null) || where=$(git grep -lF -- "$val" 2>/dev/null); then
      echo "LEAK: value of $key ($sf) found in: $where"; hits=$((hits + 1))
    fi
  done < "$sf"
done
echo "leak check: $checked values checked, $hits found"
[ $hits -eq 0 ]
