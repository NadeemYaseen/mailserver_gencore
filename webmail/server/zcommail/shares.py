# SPDX-License-Identifier: GPL-3.0-or-later
"""Shared mailboxes: apply vmail.zcom_shared_access (managed in /admin) as Dovecot ACLs.

Runs as root every minute from zcom-mail-snoozer.service. A member gets full working rights on every folder of the
shared mailbox, except administering its ACLs. The mailbox then appears for the member under "Shared/<mailbox>/…" in
ZMail, webmail and IMAP clients. Read/unread is shared (the shared namespace has no private index).
Work is only done when the wanted members or the mailbox's folder list changed since the last run (state file).
"""
import json
import os
import subprocess
import sys

from . import db

RIGHTS = ["lookup", "read", "write", "write-seen", "write-deleted", "insert", "post", "expunge", "create", "delete"]
STATE = "/var/lib/zcom-mail/shares-state.json"


def _doveadm(*args):
    return subprocess.run(["doveadm"] + list(args), capture_output=True, text=True, timeout=120)


def _folders(mailbox):
    r = _doveadm("mailbox", "list", "-u", mailbox)
    return sorted(x.strip() for x in r.stdout.splitlines() if x.strip()) if r.returncode == 0 else None


def sync():
    rows = db.q("SELECT mailbox, member FROM vmail.zcom_shared_access")
    want = {}
    for r in rows:
        want.setdefault(r["mailbox"].lower(), set()).add(r["member"].lower())
    try:
        with open(STATE) as f:
            have = {k: {"members": set(v["members"]), "folders": v["folders"]} for k, v in json.load(f).items()}
    except (OSError, ValueError):
        have = {}
    new_state = {}
    for mbx in sorted(set(want) | set(have)):
        members = want.get(mbx, set())
        folders = _folders(mbx)
        if folders is None:                      # mailbox gone: forget it
            continue
        old = have.get(mbx, {"members": set(), "folders": []})
        add = members - old["members"]
        remove = old["members"] - members
        new_folders = [f for f in folders if f not in old["folders"]]
        changed = False
        for f in folders:
            targets = members if f in new_folders else add
            for m in sorted(targets):
                r = _doveadm("acl", "set", "-u", mbx, f, "user=" + m, *RIGHTS)
                if r.returncode != 0:
                    print("shares: acl set %s %s %s failed: %s" % (mbx, f, m, r.stderr.strip()), file=sys.stderr)
                changed = True
            for m in sorted(remove):
                _doveadm("acl", "delete", "-u", mbx, f, "user=" + m)
                changed = True
        if changed:
            _doveadm("acl", "recalc", "-u", mbx)
            print("shares: %s -> members %s (added %s, removed %s, new folders %d)" % (
                mbx, sorted(members), sorted(add), sorted(remove), len(new_folders)))
        if members:
            new_state[mbx] = {"members": sorted(members), "folders": folders}
    tmp = STATE + ".tmp"
    with open(tmp, "w") as f:
        json.dump(new_state, f)
    os.replace(tmp, STATE)


if __name__ == "__main__":
    sync()
