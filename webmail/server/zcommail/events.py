# SPDX-License-Identifier: GPL-3.0-or-later
"""Live updates for open app windows (Server-Sent Events).

One watcher per mailbox while at least one window is listening:
  - IMAP IDLE on INBOX, so new Inbox mail shows up within a second or two;
  - every 30 s a STATUS sweep of all other folders (mail filtered by Sieve rules lands there directly, and
    Dovecot has no NOTIFY), so filtered mail shows up within half a minute.
Events: {"type": "new", "acct", "folder", "uid", "from", "subject"} and {"type": "changed", "acct"}.

Several webmail workers (roadmap S-01): with Redis configured ([live] redis, or GENCORE_REDIS), one worker per
mailbox holds a lease (gencore:webmail:lead:<mailbox>) and runs the IMAP watcher; it publishes events on
gencore:webmail:ev:<mailbox> and every worker hands them to its own windows. When the leader stops (no windows left
there, or the worker died) another worker with windows for that mailbox takes over within LEASE_CHECK seconds.
Without Redis every worker watches for its own windows.
"""
import json
import os
import socket
import threading
import time
import uuid

from . import config, imap, mime

SWEEP_EVERY = 30
IDLE_SLICE = 25
LINGER = 60          # keep a watcher this long after the last window disconnected
LEASE = 90           # a leader renews its lease every IDLE_SLICE seconds
LEASE_CHECK = 10     # a follower looks for a free lease this often
PREFIX = "gencore:webmail:"
WORKER = "%s-%d-%s" % (socket.gethostname(), os.getpid(), uuid.uuid4().hex[:8])

_RENEW = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('expire', KEYS[1], ARGV[2]) else return 0 end"
_RELEASE = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end"

_redis = None
_redis_tried = 0.0


def redis_client():
    """The shared Redis connection, or None (not configured, module missing, or down: retried every minute)."""
    global _redis, _redis_tried
    if _redis is not None or not config.REDIS_URL or time.time() - _redis_tried < 60:
        return _redis
    _redis_tried = time.time()
    try:
        import redis
        r = redis.Redis.from_url(config.REDIS_URL, socket_timeout=5, socket_connect_timeout=3, health_check_interval=30)
        r.ping()
        _redis = r
        threading.Thread(target=_listen, daemon=True, name="events-redis").start()
    except Exception:
        _redis = None
    return _redis


def _listen():
    """Hand events published by any worker to this worker's windows."""
    global _redis
    while True:
        r = _redis
        if r is None:
            return
        try:
            ps = r.pubsub(ignore_subscribe_messages=True)
            ps.psubscribe(PREFIX + "ev:*")
            for m in ps.listen():
                if m.get("type") != "pmessage":
                    continue
                ch = m["channel"].decode() if isinstance(m["channel"], bytes) else m["channel"]
                try:
                    ev = json.loads(m["data"])
                except ValueError:
                    continue
                _deliver_local(ch[len(PREFIX) + 3:], ev)
        except Exception:
            time.sleep(3)


class Sub:
    """One open window of one sign-in, for one mailbox."""

    def __init__(self, session_id, email_addr, cb, password_fn):
        self.session_id, self.email, self.cb, self.password_fn = session_id, email_addr, cb, password_fn

    def close(self):
        with _lock:
            subs = _subs.get(self.email)
            if subs is not None:
                subs.discard(self)
                if not subs:
                    del _subs[self.email]
            _last_sub[self.email] = time.time()


_subs = {}           # mailbox -> {Sub}
_last_sub = {}       # mailbox -> when its last window here closed
_watchers = {}       # mailbox -> Watcher in this worker
_lock = threading.Lock()


def _local_subs(email_addr):
    with _lock:
        return list(_subs.get(email_addr, ()))


def _deliver_local(email_addr, ev):
    for sub in _local_subs(email_addr):
        try:
            sub.cb(ev)
        except Exception:
            pass


def _wanted_here(email_addr):
    with _lock:
        return bool(_subs.get(email_addr)) or time.time() - _last_sub.get(email_addr, 0) < LINGER


class Watcher(threading.Thread):
    def __init__(self, email_addr):
        super().__init__(daemon=True, name="watch-%s" % email_addr)
        self.key = self.email = email_addr
        self.stop = False
        self.uidnext = {}      # folder -> UIDNEXT seen
        self.unseen = {}
        self.lease_key = PREFIX + "lead:" + email_addr

    def emit(self, ev):
        r = redis_client()
        if r is not None:
            try:
                r.publish(PREFIX + "ev:" + self.email, json.dumps(ev))
                return
            except Exception:
                pass
        _deliver_local(self.email, ev)

    def _lease(self, renew=False):
        """True if this worker may watch the mailbox (always, without Redis)."""
        r = redis_client()
        if r is None:
            return True
        try:
            if renew:
                return bool(r.eval(_RENEW, 1, self.lease_key, WORKER, LEASE))
            return bool(r.set(self.lease_key, WORKER, nx=True, ex=LEASE)) or r.get(self.lease_key) == WORKER.encode()
        except Exception:
            return True          # Redis gone: watch here rather than not at all

    def _release(self):
        r = redis_client()
        if r is not None:
            try:
                r.eval(_RELEASE, 1, self.lease_key, WORKER)
            except Exception:
                pass

    def _password(self):
        """A password from one of this worker's current windows for the mailbox (never one of a closed sign-in)."""
        for sub in _local_subs(self.email):
            try:
                return sub.password_fn()
            except Exception:
                continue
        raise imap.LoginError("no window left")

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
        try:
            self._run()
        finally:
            self._release()
            with _lock:
                if _watchers.get(self.key) is self:
                    del _watchers[self.key]
                    if _subs.get(self.key) and not self.stop:     # a window arrived while this one was ending
                        w = _watchers[self.key] = Watcher(self.key)
                        w.start()

    def _run(self):
        backoff = 5
        while not self.stop:
            if not _wanted_here(self.email):
                return
            if not self._lease():                 # another worker watches: its events reach us through Redis
                time.sleep(LEASE_CHECK)
                continue
            c = None
            try:
                c = imap.connect(self.email, self._password())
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
                    if not _wanted_here(self.email) or not self._lease(renew=True):
                        break
                if not _wanted_here(self.email):
                    return
            except imap.LoginError:
                return
            except Exception:
                time.sleep(backoff)
                backoff = min(backoff * 2, 120)
            finally:
                if c is not None:
                    try:
                        c.logout()
                    except Exception:
                        pass


def subscribe(session, email_addr, cb):
    sub = Sub(session.id, email_addr, cb, lambda: session.password(email_addr))
    with _lock:
        _subs.setdefault(email_addr, set()).add(sub)
        w = _watchers.get(email_addr)
        if w is None or w.stop or not w.is_alive():
            w = _watchers[email_addr] = Watcher(email_addr)
            w.start()
    return sub


def drop_session(session_id):
    """Sign-out: close this sign-in's windows in this worker (other workers notice through the session check)."""
    with _lock:
        for email_addr, subs in list(_subs.items()):
            for sub in [x for x in subs if x.session_id == session_id]:
                subs.discard(sub)
            if not subs:
                del _subs[email_addr]
                _last_sub[email_addr] = 0
