# SPDX-License-Identifier: GPL-3.0-or-later
"""Mailing-list links (roadmap I-04): one-click unsubscribe (RFC 8058) and join confirmation (double opt-in).

The list engine (config/sbin/gencore-list) puts these links in list mail:
  /app/api/lists/u?m=MEMBER&t=HMAC          List-Unsubscribe. GET shows a button; POST (the button, or a mail
                                            provider's one-click "List-Unsubscribe=One-Click") unsubscribes.
  /app/api/lists/confirm?m=MEMBER&t=TOKEN   the confirmation link mailed to a pending member.
No sign-in: the signed token is the authority, and it only acts on its own member. GET never changes anything, so
link scanners in mail filters cannot unsubscribe people.
"""
import hashlib
import hmac
import html
import time

from . import db

STYLE = ("body{font:16px/1.5 system-ui,-apple-system,'Segoe UI',sans-serif;background:#f4f6fa;color:#1d2433;margin:0}"
         "main{max-width:440px;margin:12vh auto;background:#fff;border-radius:14px;padding:32px;"
         "box-shadow:0 2px 12px rgba(0,0,0,.08)}h1{font-size:20px;margin:0 0 12px}p{margin:0 0 16px}"
         "button{font:inherit;background:#0054a6;color:#fff;border:0;border-radius:8px;padding:10px 18px;cursor:pointer}")


def page(title, text, form=None):
    btn = ""
    if form:
        btn = ('<form method="post"><input type="hidden" name="List-Unsubscribe" value="One-Click">'
               '<button type="submit">%s</button></form>' % html.escape(form))
    return ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            '<meta name="robots" content="noindex"><title>%s</title><style>%s</style></head><body><main><h1>%s</h1><p>%s</p>%s'
            '</main></body></html>') % (html.escape(title), STYLE, html.escape(title), html.escape(text), btn)


def _member(mid):
    return db.one("SELECT lm.id, lm.email, lm.status, lm.token, m.address, m.name, m.secret FROM vmail.list_members lm "
                  "JOIN vmail.maillists m ON m.id = lm.list_id WHERE lm.id=%s", (mid,))


def _unsub_ok(row, tok):
    if not row or not row["secret"] or not tok:
        return False
    want = hmac.new(row["secret"].encode(), ("u:%d:%s" % (row["id"], row["email"].lower())).encode(), hashlib.sha256).hexdigest()[:40]
    return hmac.compare_digest(want, tok)


def unsubscribe(mid, tok, do_it):
    """(status code, html)"""
    row = _member(mid)
    if not _unsub_ok(row, tok):
        return 400, page("Link not valid", "This unsubscribe link is not valid. Use the link from a recent list message.")
    name = row["name"] or row["address"]
    if row["status"] in ("unsubscribed", "disabled"):
        return 200, page("Unsubscribed", "%s no longer gets mail from %s." % (row["email"], name))
    if not do_it:
        return 200, page("Leave %s?" % name, "Stop sending mail from %s to %s." % (name, row["email"]), form="Unsubscribe")
    db.run("UPDATE vmail.list_members SET status='unsubscribed', token='', updated=%s WHERE id=%s", (int(time.time()), row["id"]))
    return 200, page("Unsubscribed", "%s no longer gets mail from %s." % (row["email"], name))


def confirm(mid, tok, do_it):
    row = _member(mid)
    if not row or not tok or not row["token"] or not hmac.compare_digest(row["token"], tok):
        if row and row["status"] == "active":
            return 200, page("You are a member", "%s is on %s." % (row["email"], row["name"] or row["address"]))
        return 400, page("Link not valid", "This confirmation link is not valid or was already used.")
    name = row["name"] or row["address"]
    if not do_it:
        return 200, page("Join %s?" % name, "Confirm that %s wants mail from %s." % (row["email"], name), form="Join")
    db.run("UPDATE vmail.list_members SET status='active', token='', updated=%s WHERE id=%s AND status='pending'",
           (int(time.time()), row["id"]))
    return 200, page("Welcome", "%s is now on %s. To post, write to %s." % (row["email"], name, row["address"]))
