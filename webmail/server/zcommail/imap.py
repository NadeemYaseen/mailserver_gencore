# SPDX-License-Identifier: GPL-3.0-or-later
"""IMAP access to the local Dovecot: a small per-session connection pool plus the mailbox operations."""
import contextlib
import re
import urllib.parse
import datetime
import email.utils
import ssl
import threading
import time
from email.parser import BytesHeaderParser

from imapclient import IMAPClient
from imapclient.exceptions import IMAPClientError, LoginError  # noqa: F401  (re-exported for main)

from . import __version__, config, mime

IDLE_CLOSE = 180          # close pooled connections unused for this long (seconds)
NOOP_AFTER = 60           # check a pooled connection with NOOP if unused for this long
PAGE = 50
ROLE_FLAGS = {b"\\Sent": "sent", b"\\Drafts": "drafts", b"\\Trash": "trash", b"\\Junk": "junk", b"\\Archive": "archive"}
SNOOZED = "Snoozed"
SHARED = "Shared/"     # Dovecot shared namespace prefix: Shared/<owner>/<folder>; Shared/<owner> itself is its INBOX
SHARED_ROLES = {"sent": "sent", "drafts": "drafts", "trash": "trash", "junk": "junk", "spam": "junk", "archive": "archive"}
ROLE_ORDER = {"inbox": 0, "snoozed": 0.5, None: 1, "drafts": 2, "sent": 3, "archive": 4, "junk": 5, "trash": 6}
HDR_FIELDS = b"CONTENT-TYPE LIST-UNSUBSCRIBE PRECEDENCE X-PRIORITY IMPORTANCE AUTO-SUBMITTED"
OTHER_CRIT = 'OR OR HEADER List-Unsubscribe "" HEADER Precedence "bulk" HEADER Precedence "list"'


class NotFound(Exception):
    pass


def _ctx():
    ctx = ssl.create_default_context()
    ctx.check_hostname = False   # we connect to 127.0.0.1; the certificate chain itself is still verified
    return ctx


def connect(email_addr, password):
    c = IMAPClient(config.IMAP_HOST, port=config.IMAP_PORT, ssl=True, ssl_context=_ctx(), timeout=30)
    c.normalise_times = False   # keep timezone-aware INTERNALDATE values
    c.login(email_addr, password)
    try:
        c.id_({"name": config.BRAND["app"], "version": __version__})
    except Exception:
        pass
    return c


class _Slot:
    __slots__ = ("client", "lock", "last", "opened")

    def __init__(self):
        self.client, self.lock, self.last, self.opened = None, threading.Lock(), 0.0, 0.0


_pool = {}
_pool_lock = threading.Lock()


def _close(slot):
    if slot.client is not None:
        try:
            slot.client.logout()
        except Exception:
            pass
        slot.client = None


@contextlib.contextmanager
def use(session, email_addr):
    """Borrow this session's connection for one mailbox (serialised per mailbox)."""
    key = (session.id, email_addr)
    with _pool_lock:
        slot = _pool.get(key)
        if slot is None:
            slot = _pool[key] = _Slot()
    with slot.lock:
        if slot.client is not None and time.time() - slot.last > NOOP_AFTER:
            try:
                slot.client.noop()
            except Exception:
                _close(slot)
        if slot.client is None:
            slot.client = connect(email_addr, session.password(email_addr))
            slot.opened = time.time()
        try:
            yield slot.client
        except (IMAPClientError, OSError, ssl.SSLError):
            _close(slot)
            raise
        finally:
            slot.last = time.time()


def age(session, email_addr):
    """Seconds since this session's connection for the mailbox was opened (0 if none)."""
    slot = _pool.get((session.id, email_addr))
    return time.time() - slot.opened if slot and slot.client is not None else 0.0


def reopen(session, email_addr):
    """Close the pooled connection, so the next use() logs in again. Dovecot only sees mailboxes that were
    shared after login on a new connection."""
    slot = _pool.get((session.id, email_addr))
    if slot is not None:
        with slot.lock:
            _close(slot)


def drop_session(session_id):
    with _pool_lock:
        keys = [k for k in _pool if k[0] == session_id]
        slots = [_pool.pop(k) for k in keys]
    for s in slots:
        with s.lock:
            _close(s)


def _reaper():
    while True:
        time.sleep(30)
        now = time.time()
        with _pool_lock:
            idle = [(k, s) for k, s in _pool.items() if now - s.last > IDLE_CLOSE]
        for k, s in idle:
            if s.lock.acquire(blocking=False):
                try:
                    if now - s.last > IDLE_CLOSE:
                        _close(s)
                        with _pool_lock:
                            _pool.pop(k, None)
                finally:
                    s.lock.release()


threading.Thread(target=_reaper, daemon=True, name="imap-reaper").start()


# ── folders ─────────────────────────────────────────────────────────

def folders(c):
    out = []
    for flags, delim, name in c.list_folders():
        if b"\\Noselect" in flags or b"\\NonExistent" in flags:
            continue
        sep = delim.decode() if isinstance(delim, bytes) else (delim or "/")
        if name.startswith(SHARED):
            owner, _, rel = name[len(SHARED):].partition(sep)
            try:
                st = c.folder_status(name, [b"MESSAGES", b"UNSEEN"])
                total, unread = st.get(b"MESSAGES", 0), st.get(b"UNSEEN", 0)
            except IMAPClientError:
                total, unread = 0, 0
            parts = rel.split(sep) if rel else []
            role = "inbox" if not rel else (SHARED_ROLES.get(rel.lower()) if len(parts) == 1 else None)
            out.append({"name": name, "label": "Inbox" if not rel else parts[-1], "depth": max(0, len(parts) - 1) if rel else 0,
                        "role": role, "total": total, "unread": unread, "shared": owner})
            continue
        role = "inbox" if name.upper() == "INBOX" else next((ROLE_FLAGS[f] for f in flags if f in ROLE_FLAGS), None)
        if role is None and name.lower() == "archive":
            role = "archive"
        if role is None and name == SNOOZED:
            role = "snoozed"
        try:
            st = c.folder_status(name, [b"MESSAGES", b"UNSEEN"])
            total, unread = st.get(b"MESSAGES", 0), st.get(b"UNSEEN", 0)
        except IMAPClientError:
            total, unread = 0, 0
        parts = name.split(sep)
        out.append({"name": name, "label": "Inbox" if role == "inbox" else parts[-1], "depth": len(parts) - 1,
                    "role": role, "total": total, "unread": unread})
    out.sort(key=lambda f: (1 if f.get("shared") else 0, f.get("shared") or "", ROLE_ORDER.get(f["role"], 1), f["name"].lower()))
    return out


def shared_owner(folder):
    """Owner of a shared folder (Shared/<owner>/...), or None for the account's own folders."""
    if folder and folder.startswith(SHARED):
        return folder[len(SHARED):].split("/", 1)[0] or None
    return None


def role_folder(c, role, create=False, owner=None):
    """The folder with this role in the account's own folders, or (owner=...) in that shared mailbox."""
    for f in folders(c):
        if f["role"] == role and f.get("shared") == owner:
            return f["name"]
    if create:
        name = {"snoozed": SNOOZED, "archive": "Archive", "junk": "Junk", "trash": "Trash", "sent": "Sent", "drafts": "Drafts"}[role]
        if owner:
            name = SHARED + owner + "/" + name
        try:
            c.create_folder(name)
            c.subscribe_folder(name)
        except IMAPClientError:
            pass
        return name
    return None


# ── message list ────────────────────────────────────────────────────

def _quote(s):
    return '"' + s.replace("\\", "\\\\").replace('"', '\\"') + '"'


# Labels (Gmail-style): IMAP keywords "gc-" + 8 hex, defined per user (name, colour) in the webmail settings. Keywords
# live in the mailbox, so other IMAP apps (Thunderbird tags) can see them; names stay in the settings.
LABEL_RE = re.compile(r"^gc-[0-9a-f]{8}$")
_MONTHS = ("Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec")
_TOKEN = re.compile(r'(\w+):(?:"([^"]*)"|(\S+))|"([^"]*)"|(\S+)')


def labels_of(flags):
    out = []
    for f in flags or ():
        f = f.decode("ascii", "replace") if isinstance(f, bytes) else str(f)
        if LABEL_RE.match(f):
            out.append(f)
    return out


def _imap_date(v):
    m = re.match(r"^(\d{4})-(\d{1,2})-(\d{1,2})$", v or "")
    if not m or not 1 <= int(m.group(2)) <= 12 or not 1 <= int(m.group(3)) <= 31:
        return None
    return "%d-%s-%s" % (int(m.group(3)), _MONTHS[int(m.group(2)) - 1], m.group(1))


def query_criteria(query):
    """Search box text -> IMAP criteria. Operators: from: to: subject: has:attachment is:unread|read|starred|answered
    label:<keyword> before:/after:YYYY-MM-DD; other words are looked up in From, To, Cc and Subject (as one phrase).
    The route turns label names into keywords first. Unknown operators count as words."""
    parts, words = [], []
    q = (query or "").replace("\r", " ").replace("\n", " ")[:300]
    for m in _TOKEN.finditer(q):
        key, val = (m.group(1) or "").lower(), m.group(2) if m.group(2) is not None else m.group(3)
        if not key:
            words.append(m.group(4) if m.group(4) is not None else m.group(5))
            continue
        v = (val or "").strip()
        if key == "from" and v:
            parts.append("FROM %s" % _quote(v))
        elif key in ("to", "cc") and v:
            parts.append("OR TO %s CC %s" % (_quote(v), _quote(v)))
        elif key == "subject" and v:
            parts.append("SUBJECT %s" % _quote(v))
        elif key == "has" and v.lower() in ("attachment", "attachments"):
            parts.append('HEADER Content-Type "multipart/mixed"')
        elif key == "is" and v.lower() in ("unread", "read", "starred", "flagged", "answered", "replied"):
            parts.append({"unread": "UNSEEN", "read": "SEEN", "starred": "FLAGGED", "flagged": "FLAGGED",
                          "answered": "ANSWERED", "replied": "ANSWERED"}[v.lower()])
        elif key == "label" and LABEL_RE.match(v):
            parts.append("KEYWORD %s" % v)
        elif key == "label":
            parts.append("KEYWORD gc-00000000")   # a label that does not exist matches nothing
        elif key in ("before", "after") and _imap_date(v):
            parts.append(("BEFORE %s" if key == "before" else "SINCE %s") % _imap_date(v))
        else:
            words.append(m.group(0))
    phrase = " ".join(w for w in words if w).strip()[:200]
    if phrase:
        qq = _quote(phrase)
        parts.append("OR OR OR FROM %s SUBJECT %s TO %s CC %s" % (qq, qq, qq, qq))
    return parts


def _criteria(filt, tab, query):
    parts = []
    if filt == "unread":
        parts.append("UNSEEN")
    elif filt == "flagged":
        parts.append("FLAGGED")
    elif filt == "attach":
        parts.append('HEADER Content-Type "multipart/mixed"')
    if tab == "focused":
        parts.append("NOT (%s)" % OTHER_CRIT)
    elif tab == "other":
        parts.append("(%s)" % OTHER_CRIT)
    parts += query_criteria(query)
    return " ".join(parts) or "ALL"


def _addr_list(addrs):
    out = []
    for a in addrs or ():
        if a.mailbox is None:
            continue
        mbox = a.mailbox.decode("utf-8", "replace") if isinstance(a.mailbox, bytes) else a.mailbox
        host = a.host.decode("utf-8", "replace") if isinstance(a.host, bytes) else (a.host or "")
        out.append({"name": mime.dh(a.name), "email": (mbox + "@" + host) if host else mbox})
    return out


def _b2s(v):
    return v.decode("utf-8", "replace") if isinstance(v, bytes) else ("" if v is None else str(v))


def _rfc2231(v):
    m = re.match(r"([^']*)'[^']*'(.*)", v)
    if not m:
        return urllib.parse.unquote(v)
    try:
        return urllib.parse.unquote(m.group(2), encoding=m.group(1) or "utf-8", errors="replace")
    except LookupError:
        return urllib.parse.unquote(m.group(2), errors="replace")


def _param(plist, key):
    """A parameter from a BODYSTRUCTURE (k, v, k, v...) list, decoding RFC 2047 and RFC 2231 forms."""
    if not isinstance(plist, (list, tuple)):
        return None
    d = {}
    for i in range(0, len(plist) - 1, 2):
        d[_b2s(plist[i]).lower()] = _b2s(plist[i + 1])
    if d.get(key):
        return mime.dh(d[key])
    if d.get(key + "*"):
        return _rfc2231(d[key + "*"])
    parts = [k for k in d if re.fullmatch(re.escape(key) + r"\*\d+\*?", k)]
    if parts:
        parts.sort(key=lambda k: int(re.sub(r"\D", "", k)))
        raw = "".join(d[k] for k in parts)
        return _rfc2231(raw) if parts[0].endswith("*") else raw
    return None


def attachment_names(bs, out=None, depth=0):
    """File names of real attachments (not inline signature images) from a BODYSTRUCTURE."""
    out = [] if out is None else out
    if not bs or depth > 10 or len(out) >= 20:
        return out
    if isinstance(bs[0], list):                       # multipart: first item is the list of parts
        for p in bs[0]:
            attachment_names(p, out, depth + 1)
        return out
    mt = _b2s(bs[0]).lower()
    disp, dparams = "", None
    for x in bs[7:]:
        if isinstance(x, tuple) and len(x) == 2 and isinstance(x[0], bytes) and (x[1] is None or isinstance(x[1], tuple)):
            disp, dparams = _b2s(x[0]).lower(), x[1]
            break
    name = _param(dparams, "filename") or _param(bs[2] if len(bs) > 2 else None, "name")
    cid = len(bs) > 3 and bs[3]
    if (mt + "/" + _b2s(bs[1]).lower()) in ("application/pgp-signature", "application/pkcs7-signature", "application/x-pkcs7-signature", "application/pgp-keys"):
        return out                                    # signatures, not something the user attached
    if mt == "message" and _b2s(bs[1]).lower() == "rfc822":
        out.append(name or "message.eml")
    elif disp == "attachment" or (name and mt != "text"):
        if not (mt == "image" and (cid or disp == "inline") and disp != "attachment"):
            out.append(name or ("attachment." + _b2s(bs[1]).lower()))
    return out


def _items(c, uids):
    """List entries for these uids of the selected folder, in the given order."""
    items = []
    if not uids:
        return items
    want = [b"FLAGS", b"INTERNALDATE", b"RFC822.SIZE", b"ENVELOPE", b"BODY.PEEK[HEADER.FIELDS (%s)]" % HDR_FIELDS, b"BODYSTRUCTURE", b"PREVIEW"]
    try:
        data = c.fetch(uids, want)
    except IMAPClientError:
        data = c.fetch(uids, want[:-1])
    hp = BytesHeaderParser()
    for uid in uids:
        d = data.get(uid)
        if not d:
            continue
        env = d.get(b"ENVELOPE")
        hdr = hp.parsebytes(d.get(b"BODY[HEADER.FIELDS (%s)]" % HDR_FIELDS) or b"")
        flags = d.get(b"FLAGS", ())
        prio = (hdr.get("X-Priority") or "").strip()[:1]
        when = d.get(b"INTERNALDATE")
        preview = d.get(b"PREVIEW") or b""
        if isinstance(preview, bytes):
            preview = preview.decode("utf-8", "replace")
        try:
            files = attachment_names(d.get(b"BODYSTRUCTURE"))
        except Exception:  # noqa: BLE001  (an odd structure must never break the list)
            files = []
        items.append({
            "uid": uid,
            "from": _addr_list(env.from_ if env else None),
            "to": _addr_list(env.to if env else None),
            "subject": mime.dh(env.subject) if env and env.subject else "",
            "date": when.isoformat() if when else None,
            "size": d.get(b"RFC822.SIZE", 0),
            "seen": b"\\Seen" in flags,
            "flagged": b"\\Flagged" in flags,
            "answered": b"\\Answered" in flags,
            "labels": labels_of(flags),
            "attach": bool(files) or (hdr.get("Content-Type") or "").lower().startswith("multipart/mixed"),
            "files": files[:10],
            "msgid": (env.message_id.decode("utf-8", "replace") if isinstance(env.message_id, bytes) else (env.message_id or "")) if env else "",
            "high": prio in ("1", "2") or (hdr.get("Importance") or "").strip().lower() == "high",
            "preview": " ".join(preview.split())[:200],
        })
    return items


def _flatten(t, out):
    for x in t:
        if isinstance(x, int):
            out.append(x)
        else:
            _flatten(x, out)
    return out


SUBJECT_GAP = 30 * 86400              # same-subject messages further apart than this stay separate conversations
_RE_PREFIX = re.compile(r"^\s*((re|fw|fwd|aw|wg|sv|vs|antw|tr)(\[\d+\])?\s*:\s*|\[[^\]]{0,40}\]\s*)+", re.I)
_MSGID = re.compile(rb"<[^<>\s]+>")
_IS_REPLY = re.compile(r"^\s*(\[[^\]]{0,40}\]\s*)*(re|fw|fwd|aw|wg|sv|vs|antw|tr)(\[\d+\])?\s*:", re.I)


def _base_subject(s):
    return " ".join(_RE_PREFIX.sub("", s or "").split()).lower()


def _thread_tree(c, crit, algo_list):
    for algo in algo_list:
        try:
            return c.thread(algorithm=algo, criteria=crit, charset="UTF-8")
        except Exception:  # noqa: BLE001
            continue
    return None


def _threads(c, crit, order):
    """Group the folder's matching uids into conversations, like Outlook.

    1. Dovecot THREAD=REFS joins replies by References/In-Reply-To.
    2. A reply or forward (subject starts with Re:/Fw:) that lost its reply headers joins the earlier message with the
       same subject, if it arrived within SUBJECT_GAP. Separate emails that only share a subject ("test") stay apart.
    Returns the conversations newest first, each as its uids newest first; None if the server can't thread."""
    tree = _thread_tree(c, crit, ("REFS", "REFERENCES"))
    if tree is None:
        return None
    parent = {}

    def find(u):
        while parent.get(u, u) != u:
            parent[u] = parent.get(parent[u], parent[u])
            u = parent[u]
        return u

    def union(a, b):
        ra, rb = find(a), find(b)
        if ra != rb:
            parent[ra] = rb

    for t in tree:
        us = _flatten(t if isinstance(t, (tuple, list)) else (t,), [])
        for u in us[1:]:
            union(us[0], u)
    subj = _thread_tree(c, crit, ("ORDEREDSUBJECT",))
    groups = []
    for t in subj or ():
        us = _flatten(t if isinstance(t, (tuple, list)) else (t,), [])
        if len(us) > 1:
            groups.append(us)
    if groups:
        try:
            dates = c.fetch([u for g in groups for u in g], [b"INTERNALDATE"])
            heads = c.fetch([u for g in groups for u in g], [b"BODY.PEEK[HEADER.FIELDS (SUBJECT)]"])
        except IMAPClientError:
            dates, heads = {}, {}
        hp = BytesHeaderParser()
        def subject(u):
            raw = (heads.get(u) or {}).get(b"BODY[HEADER.FIELDS (SUBJECT)]") or b""
            return mime.dh(hp.parsebytes(raw).get("Subject") or "")
        for g in groups:
            if not _base_subject(subject(g[0])):
                continue                    # "(no subject)" mail is not one conversation
            ts = sorted((d[b"INTERNALDATE"].timestamp(), u) for u in g if (d := dates.get(u)) and d.get(b"INTERNALDATE"))
            for (t0, u0), (t1, u1) in zip(ts, ts[1:]):
                if t1 - t0 <= SUBJECT_GAP and _IS_REPLY.match(subject(u1)):
                    union(u0, u1)            # a reply/forward that lost its reply headers
    out, seen = {}, []
    for u in order:                      # newest first, so a conversation is placed by its newest message
        r = find(u)
        if r not in out:
            out[r] = []
            seen.append(r)
        out[r].append(u)
    return [out[r] for r in seen]


def _sent_replies(c, folder, mids, since):
    """{message-id: [Sent uids]} for your sent messages that reply to any of these message-ids (In-Reply-To /
    References), looked up in the Sent folder that belongs with this folder. Re-selects the folder afterwards."""
    sent = role_folder(c, "sent", owner=shared_owner(folder))
    if not mids or not sent or sent == folder:
        return sent, {}, {}
    want = set(mids)
    hits, env = {}, {}
    try:
        c.select_folder(sent, readonly=True)
        crit = ["SINCE", since.strftime("%d-%b-%Y")] if since else ["ALL"]
        uids = c.search(crit)[-2000:]
        if uids:
            data = c.fetch(uids, [b"BODY.PEEK[HEADER.FIELDS (IN-REPLY-TO REFERENCES)]"])
            for u, d in data.items():
                raw = d.get(b"BODY[HEADER.FIELDS (IN-REPLY-TO REFERENCES)]") or b""
                for m in set(_MSGID.findall(raw)):
                    m = m.decode("utf-8", "replace")
                    if m in want:
                        hits.setdefault(m, []).append(u)
            mine = sorted({u for us in hits.values() for u in us})
            if mine:
                env = c.fetch(mine, [b"ENVELOPE", b"INTERNALDATE"])
    except IMAPClientError:
        hits, env = {}, {}
    finally:
        c.select_folder(folder)
    return sent, hits, env


def _mid(env):
    if not env or not env.message_id:
        return ""
    return env.message_id.decode("utf-8", "replace") if isinstance(env.message_id, bytes) else env.message_id


def messages(c, folder, page=0, filt="all", tab="all", query="", threads=False):
    c.select_folder(folder)
    crit = _criteria(filt, tab, query)
    uids = c.sort(["REVERSE ARRIVAL"], crit, charset="UTF-8")
    convs = _threads(c, crit, uids) if threads and not (query or "").strip() else None
    if convs is None:
        chunk = uids[page * PAGE:(page + 1) * PAGE]
        return {"folder": folder, "page": page, "pageSize": PAGE, "total": len(uids), "items": _items(c, chunk)}
    page_convs = convs[page * PAGE:(page + 1) * PAGE]
    items = {it["uid"]: it for it in _items(c, [g[0] for g in page_convs])}
    members = [u for g in page_convs for u in g[:300]]
    extra = c.fetch(members, [b"FLAGS", b"ENVELOPE", b"INTERNALDATE"]) if members else {}
    mids = {u: _mid(extra.get(u, {}).get(b"ENVELOPE")) for u in members}
    dates = [d[b"INTERNALDATE"] for d in extra.values() if d.get(b"INTERNALDATE")]
    since = (min(dates) - datetime.timedelta(days=1)) if dates else None
    sent, replies, senv = _sent_replies(c, folder, [m for m in mids.values() if m.startswith("<")], since)
    out = []
    for g in page_convs:
        it = items.get(g[0])
        if not it:
            continue
        mine = sorted({s for u in g[:300] for s in replies.get(mids.get(u), ())})
        if len(g) > 1 or mine:
            flags = [extra.get(u, {}).get(b"FLAGS", ()) for u in g]
            it["labels"] = sorted({k for f in flags for k in labels_of(f)})
            seq = []                      # (date, sender) of every message, oldest first: "Sana, Bilal, me"
            for u in g[:300]:
                d = extra.get(u, {})
                seq.append((d.get(b"INTERNALDATE"), _addr_list(getattr(d.get(b"ENVELOPE"), "from_", None))))
            for s in mine:
                d = senv.get(s, {})
                seq.append((d.get(b"INTERNALDATE"), _addr_list(getattr(d.get(b"ENVELOPE"), "from_", None))))
            seq.sort(key=lambda x: x[0].timestamp() if x[0] else 0)
            people = []
            for _d, f in seq:
                if f and f[0] not in people:
                    people.append(f[0])
            it.update({"thread": g, "count": len(g) + len(mine), "sent": len(mine), "sentUids": mine, "sentFolder": sent if mine else None,
                       "unread": sum(1 for f in flags if b"\\Seen" not in f),
                       "seen": all(b"\\Seen" in f for f in flags), "flagged": any(b"\\Flagged" in f for f in flags),
                       "answered": any(b"\\Answered" in f for f in flags) or bool(mine), "people": people[:4]})
        out.append(it)
    return {"folder": folder, "page": page, "pageSize": PAGE, "total": len(convs), "items": out}


def _summary(folder, uid, d):
    env = d.get(b"ENVELOPE")
    when = d.get(b"INTERNALDATE")
    preview = d.get(b"PREVIEW") or b""
    if isinstance(preview, bytes):
        preview = preview.decode("utf-8", "replace")
    mid = (env.message_id.decode("utf-8", "replace") if isinstance(env.message_id, bytes) else (env.message_id or "")) if env else ""
    return {"folder": folder, "uid": uid, "from": _addr_list(env.from_ if env else None), "to": _addr_list(env.to if env else None),
            "cc": _addr_list(env.cc if env else None), "subject": mime.dh(env.subject) if env and env.subject else "",
            "date": when.isoformat() if when else None, "seen": b"\\Seen" in d.get(b"FLAGS", ()), "msgid": mid,
            "preview": " ".join(preview.split())[:200]}


def conversation(c, folder, uids):
    """The messages of one conversation: these uids of the folder, plus your replies from the Sent folder."""
    uids = [int(u) for u in uids][:200]
    c.select_folder(folder, readonly=True)
    want = [b"FLAGS", b"INTERNALDATE", b"ENVELOPE", b"PREVIEW"]
    try:
        data = c.fetch(uids, want)
    except IMAPClientError:
        data = c.fetch(uids, want[:-1])
    out = [_summary(folder, u, data[u]) for u in uids if u in data]
    ids = [m["msgid"] for m in out if m["msgid"].startswith("<")][:30]
    sent = role_folder(c, "sent", owner=shared_owner(folder))
    if ids and sent and sent != folder:
        dates = [data[u].get(b"INTERNALDATE") for u in uids if u in data and data[u].get(b"INTERNALDATE")]
        terms = []
        for i in ids:
            q = _quote(i)
            terms += ["HEADER In-Reply-To %s" % q, "HEADER References %s" % q]
        crit = terms[-1]
        for t in reversed(terms[:-1]):
            crit = "OR %s %s" % (t, crit)
        if dates:
            since = min(dates) - datetime.timedelta(days=1)
            crit = "SINCE %s %s" % (since.strftime("%d-%b-%Y"), "(" + crit + ")")
        try:
            c.select_folder(sent, readonly=True)
            hits = c.search(crit)[-50:]
            if hits:
                sd = c.fetch(hits, want)
                have = {m["msgid"] for m in out}
                for u in hits:
                    if u in sd:
                        m = _summary(sent, u, sd[u])
                        if m["msgid"] not in have:
                            out.append(m)
        except IMAPClientError:
            pass
    out.sort(key=lambda m: m["date"] or "")
    return out


SEARCH_SKIP = ("trash", "junk")
_search_cache = {}
_search_lock = threading.Lock()


def search_all(c, cache_key, query, filt="all", page=0):
    """Search every folder (except Trash and Junk) of the account, shared mailboxes included. Newest first.
    The hit list is kept for two minutes so the next pages are quick."""
    now = time.time()
    with _search_lock:
        for k in [k for k, v in _search_cache.items() if now - v[0] > 120]:
            _search_cache.pop(k, None)
        hit = _search_cache.get(cache_key) if page else None   # page 0 is always fresh (labels, read state change)
    if hit:
        hits, labels = hit[1], hit[2]
    else:
        crit = _criteria(filt, "all", query)
        hits, labels = [], {}
        for f in folders(c):
            if f["role"] in SEARCH_SKIP or not f["total"]:
                continue
            try:
                c.select_folder(f["name"], readonly=True)
                found = c.search(crit, charset="UTF-8")[-400:]
                if not found:
                    continue
                dates = c.fetch(found, [b"INTERNALDATE"])
            except IMAPClientError:
                continue
            labels[f["name"]] = {"label": f["label"], "shared": f.get("shared")}
            for u in found:
                d = dates.get(u, {}).get(b"INTERNALDATE")
                hits.append((d.timestamp() if d else 0, f["name"], u))
        hits.sort(reverse=True)
        with _search_lock:
            _search_cache[cache_key] = (now, hits, labels)
    chunk = hits[page * PAGE:(page + 1) * PAGE]
    by_folder = {}
    for _t, f, u in chunk:
        by_folder.setdefault(f, []).append(u)
    got = {}
    for f, us in by_folder.items():
        try:
            c.select_folder(f, readonly=True)
            for it in _items(c, us):
                it["folder"] = f
                it["folderLabel"] = labels[f]["label"]
                if labels[f]["shared"]:
                    it["folderShared"] = labels[f]["shared"]
                got[(f, it["uid"])] = it
        except IMAPClientError:
            continue
    items = [got[(f, u)] for _t, f, u in chunk if (f, u) in got]
    return {"page": page, "pageSize": PAGE, "total": len(hits), "items": items}


# ── one message ─────────────────────────────────────────────────────

def _raw(c, folder, uid):
    c.select_folder(folder)
    r = c.fetch([uid], [b"FLAGS", b"RFC822.SIZE"])
    if uid not in r:
        raise NotFound()
    if r[uid].get(b"RFC822.SIZE", 0) > config.MAX_MESSAGE_BYTES:
        raise NotFound()
    raw = c.fetch([uid], [b"BODY.PEEK[]"])[uid][b"BODY[]"]
    return raw, r[uid].get(b"FLAGS", ())


def parsed(raw, acct=None):
    """(message, S/MIME info or None): signed / encrypted mail is opened, so that its text and attachments show."""
    msg = mime.parse(raw)
    ct = msg.get_content_type()
    if ct == "multipart/signed" or "pkcs7-mime" in ct:
        try:
            from . import smime
            return smime.unwrap(msg, acct or "")
        except Exception:
            return msg, {"error": "This signed or encrypted message could not be checked."}
    return msg, None


def message(c, folder, uid, mark_seen, allow_remote, cid_url, acct=None):
    raw, flags = _raw(c, folder, uid)
    if mark_seen and b"\\Seen" not in flags:
        c.add_flags([uid], [b"\\Seen"])
        flags = tuple(flags) + (b"\\Seen",)
    msg, sm = parsed(raw, acct)
    b = mime.body(msg, allow_remote, cid_url)
    date = None
    try:
        d = email.utils.parsedate_to_datetime(str(msg.get("Date")))
        date = d.isoformat() if d else None
    except Exception:
        pass
    prio = (str(msg.get("X-Priority") or "")).strip()[:1]
    invite = None
    if acct:
        try:
            from . import calendars
            invite = calendars.parse_invite(msg, acct)
        except Exception:
            invite = None
    refs = mime.referenced_cids(msg)
    return {
        "uid": uid, "folder": folder, "invite": invite,
        "subject": mime.dh(str(msg.get("Subject") or "")),
        "from": mime.addresses(msg, "From"), "to": mime.addresses(msg, "To"), "cc": mime.addresses(msg, "Cc"),
        "replyTo": mime.addresses(msg, "Reply-To"),
        "date": date, "messageId": str(msg.get("Message-ID") or ""), "references": str(msg.get("References") or ""),
        "seen": b"\\Seen" in flags, "flagged": b"\\Flagged" in flags, "answered": b"\\Answered" in flags,
        "labels": labels_of(flags),
        "high": prio in ("1", "2") or str(msg.get("Importance") or "").strip().lower() == "high",
        "html": b["html"], "plain": b["plain"], "remoteImages": b["remote"], "blockedImages": b["blocked"],
        # pictures used inside the HTML (signature logos, pasted images) are not attachments
        "attachments": [a for a in mime.attachments(msg) if not (a["cid"] and a["cid"].lower() in refs)],
        "listUnsubscribe": bool(msg.get("List-Unsubscribe")),
        "smime": sm,
    }


def part(c, folder, uid, idx=None, cid=None, acct=None):
    raw, _ = _raw(c, folder, uid)
    msg, _sm = parsed(raw, acct)
    p = mime.part_by_index(msg, idx) if idx is not None else mime.part_by_cid(msg, cid)
    if p is None:
        raise NotFound()
    data = p.get_payload(decode=True) or b""
    name = mime.dh(p.get_filename()) if p.get_filename() else "attachment"
    return data, p.get_content_type(), name


# ── changes ─────────────────────────────────────────────────────────

def set_flags(c, folder, uids, seen=None, flagged=None, add_labels=(), remove_labels=()):
    c.select_folder(folder)
    for flag, on in ((b"\\Seen", seen), (b"\\Flagged", flagged)):
        if on is True:
            c.add_flags(uids, [flag])
        elif on is False:
            c.remove_flags(uids, [flag])
    add = [k.encode() for k in add_labels if LABEL_RE.match(k)]
    rem = [k.encode() for k in remove_labels if LABEL_RE.match(k)]
    if add:
        c.add_flags(uids, add)
    if rem:
        c.remove_flags(uids, rem)


def _any(tests):
    """IMAP OR is binary: OR a OR b c."""
    tests = [t for t in tests if t]
    if not tests:
        return ""
    out = tests[-1]
    for t in reversed(tests[:-1]):
        out = "OR %s %s" % (t, out if " " not in out or out.startswith("(") else "(%s)" % out)
    return out if len(tests) == 1 else "(%s)" % out


def apply_rule(c, rule):
    """Do a rule's actions (not forwarding) on matching Inbox mail, newest 2000. Returns how many matched."""
    cond, act = rule.get("conditions") or {}, rule.get("actions") or {}
    groups = []
    groups.append(_any(["FROM %s" % _quote(v) for v in cond.get("from") or []]))
    groups.append(_any(["(OR TO %s CC %s)" % (_quote(v), _quote(v)) for v in cond.get("to") or []]))
    groups.append(_any(["SUBJECT %s" % _quote(v) for v in cond.get("subject") or []]))
    groups.append(_any(["BODY %s" % _quote(v) for v in cond.get("body") or []]))
    if cond.get("attachment"):
        groups.append('HEADER Content-Type "multipart/mixed"')
    groups = [g for g in groups if g]
    if not groups:
        return 0
    crit = " ".join(groups) if rule.get("match") == "all" else _any(groups)
    c.select_folder("INBOX")
    uids = c.search(crit, charset="UTF-8")[-2000:]
    if not uids:
        return 0
    flags = [k.encode() for k in act.get("labels") or [] if LABEL_RE.match(k)]
    if act.get("markRead"):
        flags.append(b"\\Seen")
    if act.get("flag"):
        flags.append(b"\\Flagged")
    if flags:
        c.add_flags(uids, flags)
    dest = None
    if act.get("delete"):
        dest = next((f["name"] for f in folders(c) if f["role"] == "trash"), "Trash")
    elif act.get("moveTo") and act["moveTo"] != "INBOX":
        dest = act["moveTo"]
    if dest:
        c.select_folder("INBOX")
        c.move(uids, dest)
    return len(uids)


def move(c, folder, uids, dest):
    c.select_folder(folder)
    c.move(uids, dest)


def _uidset(s):
    out = []
    for part in s.split(","):
        a, _, b = part.partition(":")
        out.extend(range(int(a), int(b or a) + 1))
    return out


def message_ids(c, uids):
    """{uid: Message-ID} for messages in the selected folder."""
    hp = BytesHeaderParser()
    data = c.fetch(uids, [b"BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)]"])
    return {u: (hp.parsebytes(d.get(b"BODY[HEADER.FIELDS (MESSAGE-ID)]") or b"").get("Message-ID") or "").strip() for u, d in data.items()}


def move_tracked(c, folder, uids, dest):
    """Move and report {old_uid: (new_uid or 0, message_id)} using COPYUID, with Message-ID as the fallback."""
    c.select_folder(folder)
    mids = message_ids(c, uids)
    c._imap.untagged_responses.pop("COPYUID", None)
    resp = c.move(uids, dest)
    codes = [x.decode() if isinstance(x, bytes) else str(x) for x in c._imap.untagged_responses.pop("COPYUID", [])]
    if not codes and resp:
        m = re.search(r"COPYUID (\S+ \S+ \S+)", resp.decode() if isinstance(resp, bytes) else str(resp))
        codes = [m.group(1)] if m else []
    new = {}
    for code in codes:
        try:
            _valid, src, dst = code.split()[:3]
            new.update(zip(_uidset(src), _uidset(dst)))
        except ValueError:
            pass
    return {u: (new.get(u, 0), mids.get(u, "")) for u in uids if u in mids}


def delete(c, folder, uids):
    """Move to Trash; messages already in Trash are deleted permanently."""
    trash = role_folder(c, "trash", create=True, owner=shared_owner(folder))
    c.select_folder(folder)
    if folder == trash:
        c.add_flags(uids, [b"\\Deleted"])
        c.uid_expunge(uids)
        return "deleted"
    c.move(uids, trash)
    return "trash"
