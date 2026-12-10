#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""List webmail (/app-next) texts that a language does not translate yet (roadmap S-07).

    tools/i18n-keys.py            missing keys per language (exit 1 if any)
    tools/i18n-keys.py --json     every key the code uses, as JSON (for translators)

Keys are the English texts in t('...') / t("...") calls, toast('...') messages, act.*(..., 'Label') toasts, the
Settings section names and the keyboard-shortcut descriptions. Mail content is never translated.
"""
import glob
import json
import os
import re
import sys

SRC = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "webmail", "next", "src")


def keys():
    out = []

    def add(s):
        if s and s not in out:
            out.append(s)
    for p in sorted(glob.glob(os.path.join(SRC, "**", "*.ts*"), recursive=True)):
        if p.endswith("i18n.ts") or os.sep + "locales" + os.sep in p:
            continue
        src = open(p, encoding="utf-8").read()
        for m in re.finditer(r'\bt\(\s*"((?:[^"\\]|\\.)*)"', src):
            add(json.loads('"%s"' % m.group(1)))
        for m in re.finditer(r"\bt\(\s*'((?:[^'\\]|\\.)*)'", src):
            add(m.group(1).replace("\\'", "'"))
        for m in re.finditer(r"\btoast\(\s*'((?:[^'\\]|\\.)*)'\s*[),]", src):
            add(m.group(1).replace("\\'", "'"))
        for m in re.finditer(r"act\.\w+\([^;]*?,\s*'([A-Z][^']*)'\)", src):
            add(m.group(1))
        for m in re.finditer(r"label: '([A-Z][^']*)'", src):
            add(m.group(1))
        if p.endswith("Settings.tsx"):
            i = src.index("const SECTIONS")
            for m in re.finditer(r"\['[a-z]+', '([^']+)'\]", src[i:src.index("];", i)]):
                add(m.group(1))
        if p.endswith("Shortcuts.tsx"):
            for m in re.finditer(r"\['[^']*', '([^']+)'\]", src):
                add(m.group(1))
    for f in ("Inbox", "Sent", "Drafts", "Junk", "Trash", "Archive", "Snoozed", "Scheduled"):
        add(f)
    return out


def dict_keys(code):
    src = open(os.path.join(SRC, "locales", code + ".ts"), encoding="utf-8").read()
    return {json.loads(m.group(1)) for m in re.finditer(r'^\s*("(?:[^"\\]|\\.)*"):', src, re.M)}


if __name__ == "__main__":
    ks = keys()
    if "--json" in sys.argv:
        print(json.dumps(ks, ensure_ascii=False, indent=1))
        sys.exit(0)
    bad = 0
    for code in ("ur", "ar"):
        have = dict_keys(code)
        # texts that are the same in every language (addresses, samples) need no entry
        miss = [k for k in ks if k not in have and not re.fullmatch(r"[\w.@…, -]*@[\w.@…, -]*|Aa|A|Cc|Bcc", k)]
        print("%s: %d of %d translated%s" % (code, len(ks) - len(miss), len(ks), "" if not miss else ", missing:"))
        for k in miss:
            print("   ", k)
        bad += len(miss)
    sys.exit(1 if bad else 0)
