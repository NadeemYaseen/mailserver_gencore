# SPDX-License-Identifier: GPL-3.0-or-later
"""Writing mail: uploads, building MIME messages, sending through Postfix submission, drafts."""
import base64
import binascii
import email.utils
import json
import os
import re
import secrets
import smtplib
import ssl
import time
import urllib.parse
from email.headerregistry import Address
from email.message import EmailMessage

from . import __version__, config, imap, mime

UPLOAD_DIR = "/var/lib/zcom-mail/uploads"
MAX_FILE = 25 * 1024 * 1024
MAX_TOTAL = 35 * 1024 * 1024        # Postfix limit is 50 MB after base64 (+37 %)
MAX_RCPTS = 100
EMAIL_RE = re.compile(r"^[^@\s<>,;\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$")
_OWN_IMG = re.compile(r'src="(?:https?://[^/"]+)?(/app/api/a/[^/"]+/cid\?[^"]+)"')   # relative or absolute
_DATA_IMG = re.compile(r'src="data:(image/(?:png|jpe?g|gif|webp));base64,([A-Za-z0-9+/=\s]+)"', re.I)


class ComposeError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status


# ── uploads (attachments added in the compose window) ───────────────

def _udir(session_id):
    d = os.path.join(UPLOAD_DIR, session_id[:32])
    os.makedirs(d, mode=0o700, exist_ok=True)
    return d


def save_upload(session_id, name, ctype, data):
    if len(data) > MAX_FILE:
        raise ComposeError(413, "Files can be up to 25 MB")
    uid = secrets.token_hex(12)
    d = _udir(session_id)
    with open(os.path.join(d, uid + ".bin"), "wb") as f:
        f.write(data)
    meta = {"id": uid, "name": (name or "attachment")[:200], "type": ctype or "application/octet-stream", "size": len(data)}
    with open(os.path.join(d, uid + ".json"), "w") as f:
        json.dump(meta, f)
    return meta


def load_upload(session_id, uid):
    if not re.fullmatch(r"[0-9a-f]{24}", uid or ""):
        raise ComposeError(400, "Bad attachment id")
    d = _udir(session_id)
    try:
        with open(os.path.join(d, uid + ".json")) as f:
            meta = json.load(f)
        with open(os.path.join(d, uid + ".bin"), "rb") as f:
            return meta, f.read()
    except OSError:
        raise ComposeError(410, "An attachment expired; please attach it again")


def purge_uploads(max_age=86400):
    now = time.time()
    for root, _dirs, files in os.walk(UPLOAD_DIR):
        for fn in files:
            p = os.path.join(root, fn)
            try:
                if now - os.path.getmtime(p) > max_age:
                    os.remove(p)
            except OSError:
                pass


# ── building the message ────────────────────────────────────────────

def _addresses(items, strict):
    out = []
    for a in (items or [])[:MAX_RCPTS]:
        em = (a.get("email") or "").strip()
        name = (a.get("name") or "").strip().replace("\r", "").replace("\n", "")[:120]
        if not EMAIL_RE.match(em):
            if strict:
                raise ComposeError(400, "Not a valid email address: %s" % (em or name or "(empty)"))
            continue
        local, dom = em.rsplit("@", 1)
        try:
            out.append(Address(display_name=name, username=local, domain=dom))
        except Exception:
            if strict:
                raise ComposeError(400, "Not a valid email address: %s" % em)
    return out


def _clean_html(html_in):
    """Outgoing HTML goes through the same allow-list (no scripts, handlers, forms...)."""
    return mime.sanitize(html_in or "", True, lambda c: "cid:" + c, quote=True, own_prefix="/app/api/a/")[0]


def build(session, acct, display_name, d, conn, from_addr=None):
    """d = compose payload (dict). conn = an IMAP connection for this account (forwarded parts, inline images)."""
    strict = not d.get("draft")
    to, cc, bcc = _addresses(d.get("to"), strict), _addresses(d.get("cc"), strict), _addresses(d.get("bcc"), strict)
    if strict and not (to or cc or bcc):
        raise ComposeError(400, "Add at least one recipient")
    if len(to) + len(cc) + len(bcc) > MAX_RCPTS:
        raise ComposeError(400, "Up to %d recipients per message" % MAX_RCPTS)

    msg = EmailMessage()
    local, dom = (from_addr or acct).rsplit("@", 1)
    msg["From"] = Address(display_name=display_name or "", username=local, domain=dom)
    if to:
        msg["To"] = to
    if cc:
        msg["Cc"] = cc
    if bcc:
        msg["Bcc"] = bcc
    msg["Subject"] = (d.get("subject") or "").replace("\r", "").replace("\n", " ")[:500]
    msg["Date"] = email.utils.formatdate(localtime=True)
    msg["Message-ID"] = email.utils.make_msgid(domain=dom)
    if d.get("inReplyTo"):
        msg["In-Reply-To"] = d["inReplyTo"]
        refs = (d.get("references") or "").split() + [d["inReplyTo"]]
        msg["References"] = " ".join(dict.fromkeys(r for r in refs if r.startswith("<")))[-2000:]
    if d.get("high"):
        msg["X-Priority"] = "1 (Highest)"
        msg["Importance"] = "High"
    if d.get("secure") and not d.get("draft"):   # S-05a: Postfix sends it to the secure-message portal (gencore-secure)
        msg["X-GenCore-Secure"] = "sender"
    msg["X-Mailer"] = config.BRAND["app"] + " " + __version__
    if d.get("draft"):
        state = {k: d.get(k) for k in ("to", "cc", "bcc", "subject", "high", "secure", "sign", "encrypt", "inReplyTo", "references", "replyOf", "mode")}
        msg["X-ZCOM-Draft"] = base64.b64encode(json.dumps(state).encode()).decode()

    html = _clean_html(d.get("html"))
    related = []   # (cid, data, ctype)

    def fetch_part(src_acct, folder, uid, idx=None, cid=None):
        """A part of a message in this account or in another account of the same session."""
        src_acct = (src_acct or acct).lower()
        if src_acct == acct:
            return imap.part(conn, folder, uid, idx=idx, cid=cid, acct=acct)
        if src_acct not in session.accounts:
            raise ComposeError(403, "That attachment belongs to an account that is not added")
        with imap.use(session, src_acct) as c2:
            return imap.part(c2, folder, uid, idx=idx, cid=cid, acct=src_acct)

    def own_img(m):
        url = urllib.parse.urlsplit(m.group(1).replace("&amp;", "&"))
        q = urllib.parse.parse_qs(url.query)
        src_acct = urllib.parse.unquote(url.path.split("/")[4]) if url.path.count("/") >= 5 else acct
        try:
            data, ctype, _ = fetch_part(src_acct, q["folder"][0], int(q["uid"][0]), cid=q["cid"][0])
        except Exception:
            return 'src=""'
        cid = email.utils.make_msgid(domain=dom)[1:-1]
        related.append((cid, data, ctype))
        return 'src="cid:%s"' % cid

    def data_img(m):
        try:
            data = base64.b64decode(re.sub(r"\s", "", m.group(2)), validate=False)
        except (binascii.Error, ValueError):
            return 'src=""'
        cid = email.utils.make_msgid(domain=dom)[1:-1]
        related.append((cid, data, m.group(1).lower().replace("jpg", "jpeg")))
        return 'src="cid:%s"' % cid

    html = _OWN_IMG.sub(own_img, html)
    html = _DATA_IMG.sub(data_img, html)
    doc = ('<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
           '<body style="font-family: Segoe UI, Calibri, Arial, sans-serif; font-size: 11pt">%s</body></html>' % html)
    msg.set_content(mime.html_to_text(html) or " ")
    msg.add_alternative(doc, subtype="html")
    if related:
        hp = msg.get_body(preferencelist=("html",))
        for cid, data, ctype in related:
            maintype, subtype = ctype.split("/", 1)
            hp.add_related(data, maintype=maintype, subtype=subtype, cid="<%s>" % cid, disposition="inline")

    total = 0
    for a in d.get("attachments") or []:
        if a.get("upload"):
            meta, data = load_upload(session.id, a["upload"])
            name, ctype = meta["name"], meta["type"]
        elif a.get("ref"):
            r = a["ref"]
            data, ctype, name = fetch_part(r.get("acct"), r["folder"], int(r["uid"]), idx=int(r["part"]))
        else:
            continue
        total += len(data)
        if total > MAX_TOTAL:
            raise ComposeError(413, "Attachments can be up to 35 MB in total")
        maintype, _, subtype = (ctype or "application/octet-stream").partition("/")
        msg.add_attachment(data, maintype=maintype or "application", subtype=subtype or "octet-stream", filename=name)

    rcpts = [a.addr_spec for a in to + cc + bcc]
    return msg, rcpts


# ── sending ─────────────────────────────────────────────────────────

def smtp_send(acct, password, msg, rcpts, env_from=None):
    ctx = ssl.create_default_context()
    ctx.check_hostname = False   # 127.0.0.1; certificate chain still verified
    try:
        with smtplib.SMTP(config.SMTP_HOST, config.SMTP_PORT, timeout=60) as s:
            s.ehlo()
            s.starttls(context=ctx)
            s.ehlo()
            s.login(acct, password)
            refused = s.send_message(msg, from_addr=env_from or acct, to_addrs=rcpts)   # Bcc header is not transmitted
    except smtplib.SMTPAuthenticationError:
        raise ComposeError(401, "The password for this account was changed. Sign in again.")
    except smtplib.SMTPRecipientsRefused as e:
        bad = ", ".join(e.recipients.keys())
        raise ComposeError(400, "The mail server refused: %s" % bad)
    except smtplib.SMTPResponseException as e:
        text = (e.smtp_error or b"").decode("utf-8", "replace")
        raise ComposeError(502 if e.smtp_code < 500 else 400, "Not sent: %s" % text[:300])
    except (smtplib.SMTPException, OSError) as e:
        raise ComposeError(503, "Could not reach the mail server: %s" % str(e)[:200])
    return list(refused.keys()) if refused else []


def append(conn, role, msg, flags, owner=None):
    folder = imap.role_folder(conn, role, create=True, owner=owner)
    res = conn.append(folder, msg.as_bytes(), flags=flags, msg_time=None)
    uid = None
    m = re.search(rb"APPENDUID \d+ (\d+)", res or b"")
    if m:
        uid = int(m.group(1))
    return folder, uid


def discard_draft(conn, uid):
    if not uid:
        return
    folder = imap.role_folder(conn, "drafts", create=True)
    try:
        conn.select_folder(folder)
        conn.add_flags([int(uid)], [b"\\Deleted"])
        conn.uid_expunge([int(uid)])
    except Exception:
        pass


def mark_original(conn, reply_of, mode):
    if not reply_of:
        return
    try:
        conn.select_folder(reply_of["folder"])
        flag = b"\\Answered" if mode in ("reply", "replyAll") else b"$Forwarded"
        conn.add_flags([int(reply_of["uid"])], [flag])
    except Exception:
        pass


def load_draft(conn, folder, uid, acct, cid_url):
    raw, _ = imap._raw(conn, folder, uid)
    msg = mime.parse(raw)
    state = {}
    try:
        state = json.loads(base64.b64decode(str(msg.get("X-ZCOM-Draft") or "")))
    except Exception:
        state = {"to": mime.addresses(msg, "To"), "cc": mime.addresses(msg, "Cc"), "bcc": mime.addresses(msg, "Bcc"),
                 "subject": mime.dh(str(msg.get("Subject") or ""))}
    refs = mime.referenced_cids(msg)   # pictures used in the text (signature logo, quoted images) stay in the text
    atts = [{"ref": {"acct": acct, "folder": folder, "uid": uid, "part": a["part"]}, "name": a["name"], "size": a["size"], "type": a["type"]}
            for a in mime.attachments(msg) if not a["inline"] and not (a["cid"] and a["cid"].lower() in refs)]
    state.update({"html": mime.quote_html(msg, True, cid_url), "attachments": atts, "draftUid": uid, "from": acct})
    return state
