# SPDX-License-Identifier: GPL-3.0-or-later
"""Push notifications for new mail (Web Push: phones with ZMail installed, and browsers).

Two halves:
- the web app stores a device's push subscription (push_subs) for every account of the signed-in session;
- `python3 -m zcommail.push` (root service zcom-mail-push) watches the Maildir "new/" directories of those accounts,
  and of the shared mailboxes their owners are members of, with inotify. New mail shows up there the moment Dovecot
  delivers it (also when a Sieve rule files it into a folder), so nothing is polled.

The notification (sender and subject) is encrypted for the device (RFC 8291, aes128gcm), so the push service in the
middle (Google, Apple, Mozilla, Microsoft) cannot read it. Requests are signed with our VAPID key (RFC 8292).
Only well-known push service hosts are ever contacted (the endpoint comes from the browser, so it is checked).
"""
import base64
import collections
import email
import email.header
import email.utils
import hashlib
import json
import os
import re
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

from . import config, db

# key folder: /etc/zcom-mail on a single server; a volume shared by webmail and push in Docker (GENCORE_VAPID_DIR)
VAPID_DIR = os.environ.get("GENCORE_VAPID_DIR", "/etc/zcom-mail")
VAPID_PRIVATE = os.path.join(VAPID_DIR, "vapid_private.pem")
VAPID_PUBLIC = os.path.join(VAPID_DIR, "vapid_public.txt")
VAPID_SUB = "mailto:" + config.BRAND["support"]
PUSH_HOSTS = re.compile(r"^(fcm\.googleapis\.com|android\.googleapis\.com|[a-z0-9-]+\.push\.apple\.com|"
                        r"[a-z0-9.-]+\.push\.services\.mozilla\.com|[a-z0-9-]+\.notify\.windows\.com)$")
SKIP_FOLDERS = {"junk", "spam", "junk e-mail", "junk email", "trash", "deleted items", "deleted messages", "sent", "sent items",
                "sent messages", "drafts", "snoozed", "archive", "outbox"}


def b64u(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def unb64u(s):
    s = s.strip()
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


def public_key():
    try:
        with open(VAPID_PUBLIC) as f:
            return f.read().strip()
    except OSError:
        return None


def valid_endpoint(url):
    try:
        u = urllib.parse.urlsplit(url)
    except ValueError:
        return False
    return u.scheme == "https" and bool(PUSH_HOSTS.match((u.hostname or "").lower())) and len(url) <= 600


# ── web side (runs inside the zcom-mail service) ────────────────────

def subscribe(session, sub, ua=""):
    endpoint = (sub or {}).get("endpoint") or ""
    keys = (sub or {}).get("keys") or {}
    p256dh, auth = keys.get("p256dh") or "", keys.get("auth") or ""
    if not valid_endpoint(endpoint):
        raise ValueError("This browser's push service is not supported")
    try:
        if len(unb64u(p256dh)) != 65 or len(unb64u(auth)) != 16:
            raise ValueError
    except Exception:  # noqa: BLE001
        raise ValueError("Bad subscription keys")
    now = int(time.time())
    db.run("DELETE FROM push_subs WHERE endpoint_hash=%s", (_h(endpoint),))
    for acct in session.accounts:
        db.run("INSERT INTO push_subs (endpoint_hash, endpoint, p256dh, auth, acct, session_id, ua, created) VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
               (_h(endpoint), endpoint, p256dh, auth, acct, session.id, (ua or "")[:200], now))
    return len(session.accounts)


def unsubscribe(session, endpoint):
    db.run("DELETE FROM push_subs WHERE endpoint_hash=%s AND session_id=%s", (_h(endpoint or ""), session.id))


def drop_session(session_id):
    db.run("DELETE FROM push_subs WHERE session_id=%s", (session_id,))


def _h(endpoint):
    return hashlib.sha256(endpoint.encode()).hexdigest()


# ── sending ─────────────────────────────────────────────────────────

class Sender:
    def __init__(self):
        from cryptography.hazmat.primitives.asymmetric import ec   # noqa: F401  (checked at start)
        import http_ece   # noqa: F401
        from py_vapid import Vapid02
        self.vapid = Vapid02.from_file(VAPID_PRIVATE)

    def send(self, endpoint, p256dh, auth, payload, ttl=3600, urgency="normal", topic=None):
        """Returns 'ok', 'gone' (subscription expired: delete it) or 'retry'."""
        import http_ece
        from cryptography.hazmat.primitives.asymmetric import ec
        if not valid_endpoint(endpoint):
            return "gone"
        body = http_ece.encrypt(json.dumps(payload).encode(), salt=os.urandom(16), private_key=ec.generate_private_key(ec.SECP256R1()),
                                dh=unb64u(p256dh), auth_secret=unb64u(auth), version="aes128gcm")
        u = urllib.parse.urlsplit(endpoint)
        headers = self.vapid.sign({"aud": "%s://%s" % (u.scheme, u.netloc), "exp": int(time.time()) + 12 * 3600, "sub": VAPID_SUB})
        headers = {k: (v.decode() if isinstance(v, bytes) else v) for k, v in headers.items()}
        headers.update({"TTL": str(ttl), "Content-Encoding": "aes128gcm", "Content-Type": "application/octet-stream", "Urgency": urgency})
        if topic:
            headers["Topic"] = topic
        req = urllib.request.Request(endpoint, data=body, headers=headers, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=15) as r:
                return "ok" if 200 <= r.status < 300 else "retry"
        except urllib.error.HTTPError as e:
            detail = e.read()[:300]
            print("push: %s answered %s: %s" % (u.netloc, e.code, detail), file=sys.stderr, flush=True)
            if e.code in (404, 410):
                return "gone"
            if e.code in (400, 401, 403, 413):
                return "gone" if e.code in (400, 413) else "retry"
            return "retry"
        except Exception as e:  # noqa: BLE001
            print("push: %s unreachable: %s" % (u.netloc, e), file=sys.stderr)
            return "retry"


# ── the watcher (root service) ──────────────────────────────────────

def _dh(v):
    try:
        return str(email.header.make_header(email.header.decode_header(v or ""))).strip()
    except Exception:  # noqa: BLE001
        return (v or "").strip()


def _maildir(acct):
    r = subprocess.run(["doveadm", "user", acct], capture_output=True, text=True, timeout=30)
    for line in r.stdout.splitlines():
        k, _, v = line.partition("\t")
        if k.strip() == "mail_path":
            return v.strip().replace("//", "/")
    return None


def _folder_of(newdir, root):
    """Maildir++: <root>/new is INBOX, <root>/.A.B/new is folder A/B (modified UTF-7)."""
    parent = os.path.dirname(newdir.rstrip("/"))
    if os.path.normpath(parent) == os.path.normpath(root):
        return "INBOX"
    name = os.path.basename(parent)[1:].replace(".", "/")
    try:
        from imapclient.imap_utf7 import decode
        return decode(name.encode())
    except Exception:  # noqa: BLE001
        return name


def _unseen_inbox(acct):
    r = subprocess.run(["doveadm", "-f", "flow", "mailbox", "status", "-u", acct, "unseen", "INBOX"], capture_output=True, text=True, timeout=20)
    m = re.search(r"unseen=(\d+)", r.stdout)
    return int(m.group(1)) if m else 0


class Watcher:
    RELOAD = 60          # seconds between re-reading subscriptions and folder lists
    BATCH = 4            # seconds to gather a burst of mail into one notification

    def __init__(self):
        import pyinotify
        self.pyinotify = pyinotify
        self.sender = Sender()
        self.wm = pyinotify.WatchManager()
        self.watches = {}          # newdir -> (wd, mailbox, root)
        self.roots = {}            # mailbox -> maildir root
        self.targets = {}          # mailbox -> {endpoint: {"subs": row, "via": acct, "shared": owner or None}}
        self.queue = collections.defaultdict(list)   # (endpoint, mailbox, folder) -> [(from, subject)]
        self.lock = threading.Lock()
        self.seen = {}             # (mailbox, message-id) -> time
        self.last_send = {}

    def reload(self):
        now = int(time.time())
        rows = db.q("SELECT p.endpoint, p.p256dh, p.auth, p.acct FROM push_subs p JOIN sessions s ON s.id = p.session_id WHERE s.expires > %s", (now,))
        shares = db.q("SELECT mailbox, member FROM vmail.zcom_shared_access")
        targets = collections.defaultdict(dict)
        for r in rows:
            a = r["acct"].lower()
            targets[a][r["endpoint"]] = {"sub": r, "via": a, "shared": None}
            for sh in shares:
                if sh["member"].lower() == a:
                    targets[sh["mailbox"].lower()].setdefault(r["endpoint"], {"sub": r, "via": a, "shared": sh["mailbox"].lower()})
        wanted = {}
        for mbx in targets:
            root = self.roots.get(mbx) or _maildir(mbx)
            if not root or not os.path.isdir(root):
                continue
            self.roots[mbx] = root
            dirs = [os.path.join(root, "new")] + [os.path.join(root, d, "new") for d in os.listdir(root)
                                                  if d.startswith(".") and d not in (".", "..") and os.path.isdir(os.path.join(root, d, "new"))]
            for d in dirs:
                if _folder_of(d, root).split("/")[-1].lower() not in SKIP_FOLDERS:
                    wanted[d] = (mbx, root)
        mask = self.pyinotify.IN_MOVED_TO | self.pyinotify.IN_CREATE
        for d in list(self.watches):
            if d not in wanted:
                self.wm.rm_watch(self.watches.pop(d)[0], quiet=True)
        for d, (mbx, root) in wanted.items():
            if d not in self.watches:
                wd = self.wm.add_watch(d, mask, quiet=True).get(d)
                if wd and wd > 0:
                    self.watches[d] = (wd, mbx, root)
        with self.lock:
            self.targets = dict(targets)
        return len(rows), len(targets), len(self.watches)

    def on_file(self, path):
        newdir = os.path.dirname(path)
        w = self.watches.get(newdir)
        name = os.path.basename(path)
        if not w or name.startswith("."):
            return
        _wd, mbx, root = w
        try:
            with open(path, "rb") as f:
                head = f.read(65536)
        except OSError:
            return
        msg = email.message_from_bytes(head.split(b"\r\n\r\n", 1)[0].split(b"\n\n", 1)[0] + b"\n\n")
        mid = (msg.get("Message-ID") or name).strip()
        now = time.time()
        if (mbx, mid) in self.seen and now - self.seen[(mbx, mid)] < 900:
            return
        self.seen[(mbx, mid)] = now
        if len(self.seen) > 5000:
            self.seen = {k: v for k, v in self.seen.items() if now - v < 900}
        name_, addr = email.utils.parseaddr(_dh(msg.get("From")))
        frm = name_ or addr or "New mail"
        subj = _dh(msg.get("Subject")) or "(no subject)"
        folder = _folder_of(newdir, root)
        with self.lock:
            for endpoint, t in self.targets.get(mbx, {}).items():
                if t["shared"] is None and addr and addr.lower() == mbx:   # your own message to yourself
                    continue
                self.queue[(endpoint, mbx, folder)].append((frm, subj, mid))

    def flush(self):
        with self.lock:
            items, self.queue = list(self.queue.items()), collections.defaultdict(list)
            targets = self.targets
        badge_cache = {}
        for (endpoint, mbx, folder), msgs in items:
            t = targets.get(mbx, {}).get(endpoint)
            if not t:
                continue
            via, owner = t["via"], t["shared"]
            label = ("" if folder == "INBOX" else folder) if not owner else (owner.split("@")[0] + (" › " + folder if folder != "INBOX" else ""))
            app_folder = folder if not owner else ("Shared/%s" % owner if folder == "INBOX" else "Shared/%s/%s" % (owner, folder))
            if len(msgs) == 1:
                title, body = msgs[0][0], msgs[0][1]
            else:
                title = "%d new emails%s" % (len(msgs), (" in " + label) if label else "")
                body = " · ".join(dict.fromkeys(m[0] for m in msgs[-3:])) + ": " + msgs[-1][1]
            if label and len(msgs) == 1:
                body = "[%s] %s" % (label, body)
            accts = [a for a, tt in ((a, targets.get(a, {}).get(endpoint)) for a in targets) if tt and tt["shared"] is None]
            if endpoint not in badge_cache:
                badge_cache[endpoint] = sum(_unseen_inbox(a) for a in accts)
            # one email = its own notification (launchers that count notifications show the number); a burst = one per folder
            tag = "zm|%s|%s" % (via, app_folder) + ("" if len(msgs) > 1 else "|" + hashlib.sha1(msgs[0][2].encode()).hexdigest()[:12])
            payload = {"title": title[:120], "body": body[:240], "acct": via, "folder": app_folder, "tag": tag,
                       "count": len(msgs), "badge": badge_cache[endpoint]}
            sub = t["sub"]
            res = self.sender.send(endpoint, sub["p256dh"], sub["auth"], payload, ttl=6 * 3600,
                                   urgency="high" if folder == "INBOX" else "normal", topic=hashlib.sha1(payload["tag"].encode()).hexdigest()[:32])
            if res == "gone":
                db.run("DELETE FROM push_subs WHERE endpoint_hash=%s", (_h(endpoint),))
                print("push: subscription expired, removed (%s)" % urllib.parse.urlsplit(endpoint).netloc)
            elif res == "ok":
                db.run("UPDATE push_subs SET last_ok=%s WHERE endpoint_hash=%s", (int(time.time()), _h(endpoint)))

    def run(self):
        outer = self

        class H(self.pyinotify.ProcessEvent):
            def process_default(self, event):
                if not event.dir:
                    try:
                        outer.on_file(event.pathname)
                    except Exception as e:  # noqa: BLE001
                        print("push: %s: %s" % (event.pathname, e), file=sys.stderr)

        notifier = self.pyinotify.Notifier(self.wm, H(), timeout=1000)
        print("push: watching %d subscriptions, %d mailboxes, %d folders" % self.reload(), flush=True)
        last_reload = last_flush = time.time()
        while True:
            if notifier.check_events():
                notifier.read_events()
                notifier.process_events()
            now = time.time()
            if now - last_flush >= self.BATCH:
                last_flush = now
                try:
                    self.flush()
                except Exception as e:  # noqa: BLE001
                    print("push: flush failed: %s" % e, file=sys.stderr)
            if now - last_reload >= self.RELOAD:
                last_reload = now
                try:
                    self.reload()
                except Exception as e:  # noqa: BLE001
                    print("push: reload failed: %s" % e, file=sys.stderr)
            sys.stdout.flush()


def ensure_keys():
    """Create the VAPID key pair once (root). The public half is what browsers subscribe with."""
    if os.path.exists(VAPID_PRIVATE) and os.path.exists(VAPID_PUBLIC):
        return
    from cryptography.hazmat.primitives import serialization
    from cryptography.hazmat.primitives.asymmetric import ec
    key = ec.generate_private_key(ec.SECP256R1())
    old = os.umask(0o077)
    try:
        with open(VAPID_PRIVATE, "wb") as f:
            f.write(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
    finally:
        os.umask(old)
    pub = key.public_key().public_bytes(serialization.Encoding.X962, serialization.PublicFormat.UncompressedPoint)
    with open(VAPID_PUBLIC, "w") as f:
        f.write(b64u(pub) + "\n")
    os.chmod(VAPID_PUBLIC, 0o644)


if __name__ == "__main__":
    ensure_keys()
    if len(sys.argv) > 1 and sys.argv[1] == "test":   # python3 -m zcommail.push test <acct>: send a test to that account's devices
        w = Watcher()
        w.reload()
        acct = sys.argv[2].lower()
        for endpoint, t in w.targets.get(acct, {}).items():
            if t["shared"] is None:
                w.queue[(endpoint, acct, "INBOX")].append((config.BRAND["app"], "Test notification: push works on this device", "test-%d" % time.time()))
        w.flush()
        print("sent")
    else:
        Watcher().run()
