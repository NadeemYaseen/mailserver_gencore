# SPDX-License-Identifier: GPL-3.0-or-later
"""Secure-message portal (roadmap S-05a): where an outside recipient reads a message sent "securely".

The link in their notice (made by config/sbin/gencore-secure) is /app/api/secure/v?i=ID&k=KEY. KEY decrypts the stored
message (AES-256-GCM; the database keeps only its SHA-256), so nobody with the database alone can read it. Opening it
also needs a one-time code mailed to the recipient's address, so a forwarded or leaked link is not enough. After the
code a cookie keeps the recipient in for 8 hours on that browser. Pages are plain server HTML with a strict CSP.
"""
import base64
import email
import email.policy
import email.utils
import hashlib
import hmac
import html
import os
import secrets
import smtplib
import time
import urllib.parse
import zlib
from email.message import EmailMessage

from cryptography.hazmat.primitives.ciphers.aead import AESGCM

from . import config, db, mime

CODE_LIFE, CODE_TRIES, CODES_PER_HOUR, PASS_LIFE = 600, 5, 5, 8 * 3600
COOKIE = "zm_sec"
STYLE = ("body{font:15px/1.55 system-ui,-apple-system,'Segoe UI',sans-serif;background:#f4f6fa;color:#1d2433;margin:0}"
         "main{max-width:760px;margin:6vh auto;background:#fff;border-radius:14px;padding:28px 32px;"
         "box-shadow:0 2px 12px rgba(0,0,0,.08)}main.s{max-width:440px}h1{font-size:20px;margin:0 0 10px}"
         "p{margin:0 0 14px}.m{color:#5b6370;font-size:13px}.hd{border-bottom:1px solid #e1e5eb;padding-bottom:12px;margin-bottom:16px}"
         ".hd b{font-weight:600}.body{overflow-wrap:anywhere}.body img{max-width:100%}"
         "button{font:inherit;background:#0054a6;color:#fff;border:0;border-radius:8px;padding:10px 18px;cursor:pointer}"
         "input,textarea{font:inherit;width:100%;box-sizing:border-box;border:1px solid #c9ced6;border-radius:8px;padding:9px 11px;margin:0 0 12px}"
         "ul.att{list-style:none;padding:0;margin:16px 0}ul.att li{margin:4px 0}a{color:#0054a6}"
         ".err{background:#fdecea;color:#8a1c13;padding:10px 12px;border-radius:8px}"
         ".ok{background:#e8f5ec;color:#1d5e33;padding:10px 12px;border-radius:8px}")
CSP = "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'"


def available():
    """Can GenCore Mail send securely here? The panel's switch (secure_on); without it, on only in the Docker build,
    whose Postfix always has the portal's filter (a single server gets it with a Postfix change)."""
    try:
        r = db.one("SELECT v FROM emailpanel.secure_settings WHERE k = 'secure_on'")
    except Exception:  # noqa: BLE001 - migration 0021 not applied
        return False
    if r is not None:
        return r["v"] == "1"
    return bool(os.environ.get("GENCORE_SERVICE"))


def _h(v):
    return hashlib.sha256(v.encode() if isinstance(v, str) else v).hexdigest()


def _page(title, inner, small=True):
    return ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            '<meta name="robots" content="noindex"><title>%s</title><style>%s</style></head><body><main%s>%s</main></body></html>'
            % (html.escape(title), STYLE, ' class="s"' if small else "", inner))


def _gone(text="This link is not valid. Ask the sender to send the message again."):
    return 404, _page("Secure message", "<h1>Secure message</h1><p>%s</p>" % html.escape(text))


def _key(k):
    try:
        b = base64.urlsafe_b64decode(k + "=" * (-len(k) % 4))
    except (ValueError, TypeError):
        return None
    return b if len(b) == 32 else None


def _row(i, k):
    """(row, key) for a valid link, or (None, error page)."""
    key = _key(k or "")
    row = db.one("SELECT * FROM vmail.secure_messages WHERE id = %s", (i,)) if key and i > 0 else None
    if not row or not hmac.compare_digest(row["key_hash"], hashlib.sha256(key).hexdigest()):
        return None, _gone()
    if row["revoked"] or row["expires"] < time.time():
        return None, _gone("This message is no longer available. Ask the sender if you still need it.")
    return row, key


def _form(action, i, k, inner, button):
    return ('<form method="post" action="%s"><input type="hidden" name="i" value="%d"><input type="hidden" name="k" value="%s">'
            '%s<button type="submit">%s</button></form>' % (action, i, html.escape(k), inner, html.escape(button)))


def _hidden_addr(a):
    local, _, dom = a.partition("@")
    return (local[:2] + "•••@" + dom) if dom else a


def _intro(row, i, k, msg="", ask_code=False):
    who = html.escape(row["sender"])
    out = "<h1>Secure message</h1><p><b>%s</b> sent you a secure message.</p>" % who
    if msg:
        out += msg
    if ask_code:
        out += "<p>Enter the code we sent to <b>%s</b>. It is valid for 10 minutes.</p>" % html.escape(_hidden_addr(row["recipient"]))
        out += _form("verify", i, k, '<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" '
                     'required autofocus placeholder="123456" aria-label="Code">', "Open the message")
        out += '<p class="m" style="margin-top:14px">No code? Check your spam folder, or</p>' + _form("code", i, k, "", "Send a new code")
    else:
        out += ("<p>To open it, we send a one-time code to <b>%s</b>.</p>" % html.escape(_hidden_addr(row["recipient"]))
                + _form("code", i, k, "", "Send me a code"))
    return _page("Secure message", out)


def _passed(row, cookie):
    return bool(cookie and row["pass_hash"] and row["pass_expires"] > time.time()
                and hmac.compare_digest(row["pass_hash"], _h(cookie)))


def _message(row, key):
    raw = zlib.decompress(AESGCM(key).decrypt(bytes(row["blob"][:12]), bytes(row["blob"][12:]),
                                               ("gencore-secure:" + row["recipient"]).encode()))
    return email.message_from_bytes(raw, policy=email.policy.default)


def _link(path, i, k, **extra):
    q = {"i": i, "k": k}
    q.update(extra)
    return "%s?%s" % (path, urllib.parse.urlencode(q))


def view(i, k, cookie, note=""):
    """GET /secure/v: the code step, or the message once the code was entered on this browser."""
    row, key = _row(i, k)
    if not row:
        return key
    if not _passed(row, cookie):
        return 200, _intro(row, i, k, ask_code=bool(row["code_hash"] and row["code_expires"] > time.time()))
    msg = _message(row, key)
    db.run("UPDATE vmail.secure_messages SET views = views + 1 WHERE id = %s", (i,))
    cid = lambda c: _link("a", i, k, cid=c) if c else _link("a", i, k, cid="")  # noqa: E731
    b = mime.body(msg, False, cid)
    att = [a for a in mime.attachments(msg) if not a["inline"]]
    hd = ('<div class="hd"><h1>%s</h1><p class="m">From <b>%s</b> · to %s · %s</p></div>'
          % (html.escape(mime.dh(msg.get("Subject") or "") or "(no subject)"), html.escape(row["sender"]),
             html.escape(row["recipient"]), html.escape(mime.dh(msg.get("Date") or ""))))
    files = ""
    if att:
        files = '<ul class="att">' + "".join('<li>📎 <a href="%s">%s</a> <span class="m">%s KB</span></li>'
                                             % (html.escape(_link("a", i, k, p=a["part"])), html.escape(a["name"]),
                                                max(1, a["size"] // 1024)) for a in att) + "</ul>"
    reply = ('<h2 style="font-size:16px;margin:26px 0 8px">Reply</h2>'
             + _form("reply", i, k, '<textarea name="text" rows="5" required maxlength="20000" aria-label="Your reply"></textarea>',
                     "Send reply")
             + '<p class="m" style="margin-top:10px">Your reply goes to %s through this secure page.</p>' % html.escape(row["sender"]))
    expiry = '<p class="m" style="margin-top:22px">Available until %s.</p>' % time.strftime("%d %b %Y", time.localtime(row["expires"]))
    return 200, _page("Secure message", (note or "") + hd + '<div class="body">%s</div>' % b["html"] + files + reply + expiry, small=False)


def send_code(i, k):
    """POST /secure/code: mail a 6-digit code to the recipient (at most 5 an hour)."""
    row, key = _row(i, k)
    if not row:
        return key
    now = int(time.time())
    window, sent = (row["codes_window"], row["codes_sent"]) if now - row["codes_window"] < 3600 else (now, 0)
    if sent >= CODES_PER_HOUR:
        return 429, _intro(row, i, k, '<p class="err">Too many codes were sent. Wait an hour and try again.</p>', True)
    code = "%06d" % secrets.randbelow(1000000)
    db.run("UPDATE vmail.secure_messages SET code_hash = %s, code_expires = %s, code_tries = 0, codes_sent = %s, codes_window = %s "
           "WHERE id = %s", (_h("%d:%s" % (i, code)), now + CODE_LIFE, sent + 1, window, i))
    dom = row["sender"].rsplit("@", 1)[-1]
    m = EmailMessage(policy=email.policy.SMTP)
    m["From"] = email.utils.formataddr(("Secure message", "noreply@" + dom))
    m["To"] = row["recipient"]
    m["Subject"] = "Your code: %s" % code
    m["Date"] = email.utils.formatdate(localtime=True)
    m["Message-ID"] = email.utils.make_msgid(domain=dom)
    m["Auto-Submitted"] = "auto-generated"
    m["X-GenCore-Secure-Notice"] = "1"
    m.set_content("Your code to open the secure message from %s is:\n\n    %s\n\nIt is valid for 10 minutes. If you did not ask "
                  "for it, you can ignore this email.\n" % (row["sender"], code))
    try:
        with smtplib.SMTP(config.RELAY_HOST, config.RELAY_PORT, timeout=60) as s:
            s.ehlo("localhost")
            s.sendmail("noreply@" + dom, [row["recipient"]], m.as_bytes())
    except (OSError, smtplib.SMTPException):
        return 503, _intro(row, i, k, '<p class="err">The code could not be sent right now. Try again in a minute.</p>')
    row["code_hash"], row["code_expires"] = "x", now + CODE_LIFE
    return 200, _intro(row, i, k, '<p class="ok">We sent a code to your email address.</p>', True)


def verify(i, k, code):
    """POST /secure/verify: check the code; returns (status, page or None, cookie value)."""
    row, key = _row(i, k)
    if not row:
        return key[0], key[1], None
    now = int(time.time())
    code = (code or "").strip()
    if not row["code_hash"] or row["code_expires"] < now or row["code_tries"] >= CODE_TRIES:
        return 400, _intro(row, i, k, '<p class="err">That code has expired. Ask for a new one.</p>'), None
    if not hmac.compare_digest(row["code_hash"], _h("%d:%s" % (i, code))):
        db.run("UPDATE vmail.secure_messages SET code_tries = code_tries + 1 WHERE id = %s", (i,))
        left = CODE_TRIES - row["code_tries"] - 1
        return 400, _intro(row, i, k, '<p class="err">That code is not right.%s</p>'
                           % (" %d tries left." % left if left > 0 else " Ask for a new one."), left > 0), None
    token = secrets.token_urlsafe(32)
    db.run("UPDATE vmail.secure_messages SET code_hash = '', pass_hash = %s, pass_expires = %s, opened = IF(opened = 0, %s, opened) "
           "WHERE id = %s", (_h(token), now + PASS_LIFE, now, i))
    return 303, None, token


def attachment(i, k, cookie, part=-1, cid=""):
    """GET /secure/a: (status, bytes, content type, file name)."""
    row, key = _row(i, k)
    if not row or not _passed(row, cookie):
        return 404, b"", "text/plain", ""
    msg = _message(row, key)
    p = mime.part_by_cid(msg, cid) if cid else mime.part_by_index(msg, part)
    if p is None:
        return 404, b"", "text/plain", ""
    return 200, p.get_payload(decode=True) or b"", p.get_content_type(), mime.dh(p.get_filename() or "") or "attachment"


def reply(i, k, cookie, text):
    """POST /secure/reply: send the recipient's answer to the sender (one of our own mailboxes)."""
    row, key = _row(i, k)
    if not row:
        return key
    if not _passed(row, cookie):
        return 403, _intro(row, i, k, '<p class="err">Open the message again with a new code to reply.</p>')
    text = (text or "").strip()[:20000]
    if not text:
        return view(i, k, cookie)
    if row["replies"] >= 50:
        return view(i, k, cookie, '<p class="err">This message has had too many replies.</p>')
    orig = _message(row, key)
    dom = row["sender"].rsplit("@", 1)[-1]
    m = EmailMessage(policy=email.policy.SMTP)
    # No address in the display name and no Reply-To to another domain: spam filters rightly score both as spoofing
    # (FROM_NEQ_DISPLAY_NAME, SPOOF_REPLYTO) and the reply would land in Junk. The address is in the text instead.
    m["From"] = email.utils.formataddr(("Secure reply from %s" % row["recipient"].replace("@", " at "), "noreply@" + dom))
    m["To"] = row["sender"]
    subj = mime.dh(orig.get("Subject") or "")
    m["Subject"] = subj if subj.lower().startswith("re:") else "Re: " + subj
    m["Date"] = email.utils.formatdate(localtime=True)
    m["Message-ID"] = email.utils.make_msgid(domain=dom)
    if row["msgid"]:
        m["In-Reply-To"] = row["msgid"]
        m["References"] = row["msgid"]
    m.set_content("%s replied through the secure-message page:\n\n%s\n\n-- \nTo answer, write to %s with "
                  "\"Send securely\" switched on (replying to this message does not reach them).\n"
                  % (row["recipient"], text, row["recipient"]))
    try:
        with smtplib.SMTP(config.RELAY_HOST, config.RELAY_PORT, timeout=60) as s:
            s.ehlo("localhost")
            s.sendmail("noreply@" + dom, [row["sender"]], m.as_bytes())
    except (OSError, smtplib.SMTPException):
        return view(i, k, cookie, '<p class="err">The reply could not be sent right now. Try again in a minute.</p>')
    db.run("UPDATE vmail.secure_messages SET replies = replies + 1 WHERE id = %s", (i,))
    return view(i, k, cookie, '<p class="ok">Your reply was sent.</p>')
