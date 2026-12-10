# SPDX-License-Identifier: GPL-3.0-or-later
"""Send later.

The user's password is only usable while they are signed in (its key lives in their cookie), so a scheduled message
is built completely when it is scheduled and handed to Postfix on 127.0.0.1:25 at the chosen time. Postfix and
iRedAPD treat 127.0.0.1 as our own network and amavis treats it as originating, so the mail is DKIM-signed like any
other. The From address was checked when the message was scheduled (the account must be signed in to this session).
The copy in Sent is added the next time the user opens the app (that needs their login).
"""
import email.utils
import os
import re
import smtplib
import threading
import time

from . import db
from . import config

DIR = "/var/lib/zcom-mail/scheduled"
_HDR_END = re.compile(rb"\r?\n\r?\n")


def _path(sid):
    return os.path.join(DIR, "%d.eml" % sid)


def _headers_split(raw):
    m = _HDR_END.search(raw)
    return (raw[:m.start()], raw[m.start():]) if m else (raw, b"")


def _set_date(raw):
    head, body = _headers_split(raw)
    date = email.utils.formatdate(localtime=True).encode()
    head, n = re.subn(rb"(?mi)^Date:[^\r\n]*(\r?\n[ \t][^\r\n]*)*", b"Date: " + date, head, count=1)
    if not n:
        head = b"Date: " + date + b"\r\n" + head
    return head + body


def _strip_bcc(raw):
    head, body = _headers_split(raw)
    head = re.sub(rb"(?mi)^Bcc:[^\r\n]*(\r?\n[ \t][^\r\n]*)*\r?\n?", b"", head)
    return head + body


def schedule(owner, acct, msg, rcpts, send_at, summary):
    os.makedirs(DIR, mode=0o700, exist_ok=True)
    with db.conn() as c, c.cursor() as cur:
        cur.execute("INSERT INTO scheduled (owner, acct, send_at, rcpts, subject, to_text, status, created) VALUES (%s,%s,%s,%s,%s,%s,'pending',%s)",
                    (owner, acct, int(send_at), "\n".join(rcpts), summary["subject"][:255], summary["to"][:255], int(time.time())))
        sid = cur.lastrowid
    with open(_path(sid), "wb") as f:
        f.write(msg.as_bytes())
    return sid


def rows_for(accounts):
    if not accounts:
        return []
    ph = ",".join(["%s"] * len(accounts))
    return db.q("SELECT id, acct, send_at, subject, to_text, status, error FROM scheduled WHERE acct IN (%s) AND status IN ('pending','failed') ORDER BY send_at" % ph, tuple(accounts))


def _row(sid, accounts):
    r = db.one("SELECT * FROM scheduled WHERE id=%s", (sid,))
    if not r or r["acct"] not in accounts:
        return None
    return r


def cancel(sid, accounts):
    """Cancel; returns (acct, raw message) so the caller can put it back in Drafts."""
    r = _row(sid, accounts)
    if not r or r["status"] not in ("pending", "failed"):
        return None, None
    db.run("UPDATE scheduled SET status='canceled' WHERE id=%s AND status IN ('pending','failed')", (sid,))
    try:
        with open(_path(sid), "rb") as f:
            raw = f.read()
        os.remove(_path(sid))
    except OSError:
        raw = None
    return r["acct"], raw


def send_now(sid, accounts):
    r = _row(sid, accounts)
    if not r or r["status"] not in ("pending", "failed"):
        return False
    db.run("UPDATE scheduled SET send_at=%s, status='pending', error=NULL WHERE id=%s", (int(time.time()), sid))
    return True


def pending_copies(acct):
    """Sent messages whose copy is not in the Sent folder yet: [(id, raw)]."""
    out = []
    for r in db.q("SELECT id FROM scheduled WHERE acct=%s AND status='sent' AND copied=0 ORDER BY sent_at LIMIT 20", (acct,)):
        try:
            with open(_path(r["id"]), "rb") as f:
                out.append((r["id"], f.read()))
        except OSError:
            db.run("UPDATE scheduled SET copied=1 WHERE id=%s", (r["id"],))
    return out


def mark_copied(sid):
    db.run("UPDATE scheduled SET copied=1 WHERE id=%s", (sid,))
    try:
        os.remove(_path(sid))
    except OSError:
        pass


def _deliver(r):
    with open(_path(r["id"]), "rb") as f:
        raw = _set_date(f.read())
    with open(_path(r["id"]), "wb") as f:     # the Sent copy should carry the real send time
        f.write(raw)
    rcpts = [x for x in (r["rcpts"] or "").split("\n") if x]
    with smtplib.SMTP(config.RELAY_HOST, config.RELAY_PORT, timeout=60) as s:
        s.ehlo("localhost")
        refused = s.sendmail(r["acct"], rcpts, _strip_bcc(raw))
    return refused


STUCK = 600   # a send claimed this long ago without an outcome was cut off by a restart: try it again


def _worker():
    while True:
        try:
            now = int(time.time())
            db.run("UPDATE scheduled SET status='pending', sent_at=NULL WHERE status='sending' AND (sent_at IS NULL OR sent_at < %s)",
                   (now - STUCK,))
            for r in db.q("SELECT * FROM scheduled WHERE status='pending' AND send_at<=%s ORDER BY send_at LIMIT 20", (now,)):
                # the claim is atomic, so with several webmail workers each message is sent once; sent_at = claimed at
                if not db.run("UPDATE scheduled SET status='sending', sent_at=%s WHERE id=%s AND status='pending'", (now, r["id"])):
                    continue
                try:
                    refused = _deliver(r)
                    err = ("Refused: " + ", ".join(refused)) if refused else None
                    db.run("UPDATE scheduled SET status='sent', sent_at=%s, error=%s WHERE id=%s", (int(time.time()), err, r["id"]))
                except Exception as e:
                    db.run("UPDATE scheduled SET status='failed', error=%s WHERE id=%s", (str(e)[:250], r["id"]))
        except Exception:
            pass
        time.sleep(20)


def start():
    os.makedirs(DIR, mode=0o700, exist_ok=True)
    threading.Thread(target=_worker, daemon=True, name="send-later").start()
