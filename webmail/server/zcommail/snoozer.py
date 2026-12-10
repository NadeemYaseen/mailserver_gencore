# SPDX-License-Identifier: GPL-3.0-or-later
r"""Wake snoozed messages. Run as root by zcom-mail-snoozer.timer every minute.

Each due message is copied back into INBOX with today's date and without \Seen (so it shows at the top,
unread, and the app's IDLE watcher notifies), then removed from Snoozed. Root opens the mailbox with
`doveadm exec imap -u <user>`, so no user password is needed or stored.
"""
import datetime
import shlex
import sys
import time
from email.parser import BytesHeaderParser
from itertools import groupby

from imapclient import IMAPClient
from imapclient.exceptions import IMAPClientError

from . import db
from .imap import SNOOZED


class _Doveadm(IMAPClient):
    def _set_read_timeout(self):   # a pipe has no socket timeout
        pass


def _open(user):
    return _Doveadm("doveadm exec imap -u " + shlex.quote(user), stream=True, ssl=False)


def _msgid(raw_hdr):
    return (BytesHeaderParser().parsebytes(raw_hdr or b"").get("Message-ID") or "").strip()


def _find(c, row):
    uid = row["uid"]
    if uid:
        d = c.fetch([uid], [b"BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)]"]).get(uid)
        if d and (not row["msgid"] or _msgid(d.get(b"BODY[HEADER.FIELDS (MESSAGE-ID)]")) == row["msgid"]):
            return uid
    if row["msgid"]:
        hits = c.search(["HEADER", "Message-ID", row["msgid"]])
        if hits:
            return hits[0]
    return None


def wake(c, rows):
    try:
        c.select_folder(SNOOZED)
    except IMAPClientError:        # folder gone: nothing left to wake
        for r in rows:
            db.run("DELETE FROM snoozed WHERE id=%s", (r["id"],))
        return
    for r in rows:
        uid = _find(c, r)
        if uid:
            d = c.fetch([uid], [b"BODY.PEEK[]", b"FLAGS"])[uid]
            flags = [f for f in d.get(b"FLAGS", ()) if f not in (b"\\Seen", b"\\Recent", b"\\Deleted")]
            c.append("INBOX", d[b"BODY[]"], flags, msg_time=datetime.datetime.now().astimezone())
            c.delete_messages([uid])
            c.uid_expunge([uid])
            print("woke %s uid=%s msgid=%s" % (r["acct"], uid, r["msgid"][:80]))
        db.run("DELETE FROM snoozed WHERE id=%s", (r["id"],))


def main():
    rows = db.q("SELECT * FROM snoozed WHERE until_ts <= %s ORDER BY acct, until_ts", (int(time.time()),))
    for acct, group in groupby(rows, key=lambda r: r["acct"]):
        group = list(group)
        try:
            c = _open(acct)
            try:
                wake(c, group)
            finally:
                try:
                    c.logout()
                except Exception:
                    pass
        except Exception as e:  # noqa: BLE001  (one mailbox must not stop the others)
            print("snoozer: %s failed: %s" % (acct, e), file=sys.stderr)


if __name__ == "__main__":
    main()
    # the same root timer also applies shared-mailbox access (see shares.py)
    try:
        from . import shares
        shares.sync()
    except Exception as e:  # noqa: BLE001
        print("shares: %s" % e, file=sys.stderr)
    # and answers invitations sent to rooms and equipment (resources.py, I-05)
    try:
        from . import resources
        resources.run()
    except Exception as e:  # noqa: BLE001
        print("resources: %s" % e, file=sys.stderr)
