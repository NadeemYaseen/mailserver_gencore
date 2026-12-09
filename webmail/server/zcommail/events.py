# SPDX-License-Identifier: GPL-3.0-or-later
"""Live updates for open app windows (Server-Sent Events).

One watcher thread per (session, mailbox) while at least one window is listening:
  - IMAP IDLE on INBOX, so new Inbox mail shows up within a second or two;
  - every 30 s a STATUS sweep of all other folders (mail filtered by Sieve rules lands there directly, and
    Dovecot has no NOTIFY), so filtered mail shows up within half a minute.
Events: {"type": "new", "acct", "folder", "uid", "from", "subject"} and {"type": "changed", "acct"}.
"""
import threading
import time

from . import imap, mime

SWEEP_EVERY = 30
IDLE_SLICE = 25
LINGER = 60          # keep a watcher this long after the last window disconnected


class Watcher(threading.Thread):
    def __init__(self, key, email_addr, password_fn):
        super().__init__(daemon=True, name="watch-%s" % email_addr)
        self.key, self.email, self.password_fn = key, email_addr, password_fn
        self.subs = set()
        self.lock = threading.Lock()
        self.last_sub = time.time()
        self.stop = False
        self.uidnext = {}      # folder -> UIDNEXT seen
        self.unseen = {}

    def emit(self, ev):
        with self.lock:
            subs = list(self.subs)
        for cb in subs:
            try:
                cb(ev)
            except Exception:
                pass

    def _new_in(self, c, folder, since_uid):
        """Report messages with UID >= since_uid in folder (max 5 notifications)."""
        c.select_folder(folder, readonly=True)
        uids = [u for u in c.search(["UID", "%d:*" % since_uid]) if u >= since_uid]
        if not uids:
            return
        data = c.fetch(uids[-5:], [b"ENVELOPE", b"FLAGS"])
        for uid in uids[-5:]:
            d = data.get(uid) or {}
            env = d.get(b"ENVELOPE")
            if b"\\Seen" in d.get(b"FLAGS", ()):
                continue
            frm = imap._addr_list(env.from_ if env else None)
            self.emit({"type": "new", "acct": self.email, "folder": folder, "uid": uid,
                       "from": (frm[0]["name"] or frm[0]["email"]) if frm else "",
                       "subject": mime.dh(env.subject) if env and env.subject else ""})

    def _sweep(self, c, first=False):
        changed = False
        for f in c.list_folders():
            flags, _d, name = f
            if b"\\Noselect" in flags or b"\\NonExistent" in flags:
                continue
            try:
                st = c.folder_status(name, [b"UIDNEXT", b"UNSEEN"])
            except Exception:
                continue
            nxt, uns = st.get(b"UIDNEXT", 0), st.get(b"UNSEEN", 0)
            old = self.uidnext.get(name)
            shared_noise = name.startswith(imap.SHARED) and name.rsplit("/", 1)[-1].lower() in imap.SHARED_ROLES
            if not first and old is not None and nxt > old and name != "INBOX" and not shared_noise and not (flags and (b"\\Sent" in flags or b"\\Drafts" in flags or b"\\Trash" in flags or b"\\Junk" in flags)):
                self._new_in(c, name, old)
            if not first and (old != nxt or self.unseen.get(name) != uns):
                changed = True
            self.uidnext[name], self.unseen[name] = nxt, uns
        return changed

    def run(self):
        backoff = 5
        while not self.stop:
            c = None
            try:
                c = imap.connect(self.email, self.password_fn())
                self._sweep(c, first=True)
                c.select_folder("INBOX", readonly=True)
                inbox_next = c.folder_status("INBOX", [b"UIDNEXT"]).get(b"UIDNEXT", 1)
                last_sweep = time.time()
                backoff = 5
                while not self.stop:
                    c.idle()
                    resp = c.idle_check(timeout=IDLE_SLICE)
                    c.idle_done()
                    if any(r[1] in (b"EXISTS",) for r in resp if isinstance(r, tuple) and len(r) > 1):
                        self._new_in(c, "INBOX", inbox_next)
                        inbox_next = c.folder_status("INBOX", [b"UIDNEXT"]).get(b"UIDNEXT", inbox_next)
                        self.emit({"type": "changed", "acct": self.email})
                        c.select_folder("INBOX", readonly=True)
                    elif resp:
                        self.emit({"type": "changed", "acct": self.email})
                    if time.time() - last_sweep >= SWEEP_EVERY:
                        if self._sweep(c):
                            self.emit({"type": "changed", "acct": self.email})
                        c.select_folder("INBOX", readonly=True)
                        last_sweep = time.time()
                    with self.lock:
                        idle_alone = not self.subs and time.time() - self.last_sub > LINGER
                    if idle_alone:
                        self.stop = True
            except imap.LoginError:
                self.stop = True
            except Exception:
                time.sleep(backoff)
                backoff = min(backoff * 2, 120)
            finally:
                if c is not None:
                    try:
                        c.logout()
                    except Exception:
                        pass
        with _lock:
            if _watchers.get(self.key) is self:
                del _watchers[self.key]


_watchers = {}
_lock = threading.Lock()


class Subscription:
    def __init__(self, watcher, cb):
        self.w, self.cb = watcher, cb

    def close(self):
        with self.w.lock:
            self.w.subs.discard(self.cb)
            self.w.last_sub = time.time()


def subscribe(session, email_addr, cb):
    key = (session.id, email_addr)
    with _lock:
        w = _watchers.get(key)
        if w is None or w.stop:
            w = Watcher(key, email_addr, lambda: session.password(email_addr))
            _watchers[key] = w
            w.start()
    with w.lock:
        w.subs.add(cb)
        w.last_sub = time.time()
    return Subscription(w, cb)


def drop_session(session_id):
    with _lock:
        for k, w in list(_watchers.items()):
            if k[0] == session_id:
                w.stop = True
