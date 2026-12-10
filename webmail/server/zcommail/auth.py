# SPDX-License-Identifier: GPL-3.0-or-later
"""Sessions, credential storage and login rate limiting.

Cookie value = <sid>.<key> (both 32 random bytes, base64url). The database stores only sha256(sid) and each
mailbox password encrypted with AES-GCM under <key>, so a database dump alone cannot reveal any password.
"""
import base64
import hashlib
import json
import os
import secrets
import time

from cryptography.hazmat.primitives.ciphers.aead import AESGCM

from . import config, db

FAIL_WINDOW = 15 * 60
MAX_FAIL_IP = 10
MAX_FAIL_USER = 5


def _b64e(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def _b64d(s):
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


def _sid_hash(sid):
    return hashlib.sha256(sid).hexdigest()


def _enc(key, sid_hash, email, secret):
    nonce = os.urandom(12)
    return nonce + AESGCM(key).encrypt(nonce, secret.encode(), (sid_hash + "|" + email).encode())


def _dec(key, sid_hash, email, blob):
    return AESGCM(key).decrypt(bytes(blob[:12]), bytes(blob[12:]), (sid_hash + "|" + email).encode()).decode()


def log(event, email, ip, detail=""):
    """One line per auth event; a fail2ban jail can watch it (the IMAP logins themselves come from 127.0.0.1)."""
    try:
        os.makedirs(os.path.dirname(config.AUTH_LOG), exist_ok=True)
        with open(config.AUTH_LOG, "a") as f:
            f.write("%s zcom-mail %s user=<%s> rip=%s %s\n" % (time.strftime("%Y-%m-%dT%H:%M:%S%z"), event, email, ip, detail))
    except OSError:
        pass


def domain_allowed(email):
    return "@" in email and email.rsplit("@", 1)[1].lower() in config.DOMAINS


def blocked(email, ip):
    since = int(time.time()) - FAIL_WINDOW
    r = db.one("SELECT SUM(ip=%s) AS by_ip, SUM(email=%s) AS by_user FROM login_attempts WHERE ok=0 AND ts>=%s", (ip, email, since))
    return bool(r and ((r["by_ip"] or 0) >= MAX_FAIL_IP or (r["by_user"] or 0) >= MAX_FAIL_USER))


def record_attempt(email, ip, ok):
    db.run("INSERT INTO login_attempts (ip, email, ts, ok) VALUES (%s,%s,%s,%s)", (ip, email, int(time.time()), 1 if ok else 0))
    db.run("DELETE FROM login_attempts WHERE ts < %s", (int(time.time()) - 86400,))


class Session:
    def __init__(self, sid_hash, key, row, accounts):
        self.id = sid_hash
        self.key = key
        self.primary = row["primary_email"]
        self.remember = bool(row["remember"])
        self._accounts = accounts  # email -> encrypted blob, in display order

    @property
    def accounts(self):
        return list(self._accounts.keys())

    def password(self, email):
        if email not in self._accounts:
            raise KeyError(email)
        return _dec(self.key, self.id, email, self._accounts[email])


def create(email, password, ip, ua, remember):
    sid, key = secrets.token_bytes(32), secrets.token_bytes(32)
    h = _sid_hash(sid)
    now = int(time.time())
    life = config.REMEMBER_DAYS * 86400 if remember else config.SESSION_HOURS * 3600
    db.run("INSERT INTO sessions (id, primary_email, created, last_seen, expires, remember, ip, ua) VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
           (h, email, now, now, now + life, 1 if remember else 0, ip, (ua or "")[:255]))
    db.run("INSERT INTO session_accounts (session_id, email, secret, position) VALUES (%s,%s,%s,0)", (h, email, _enc(key, h, email, password)))
    return _b64e(sid) + "." + _b64e(key), life


def load(cookie):
    if not cookie or "." not in cookie:
        return None
    try:
        sid_s, key_s = cookie.split(".", 1)
        sid, key = _b64d(sid_s), _b64d(key_s)
    except Exception:
        return None
    if len(sid) != 32 or len(key) != 32:
        return None
    h = _sid_hash(sid)
    now = int(time.time())
    row = db.one("SELECT * FROM sessions WHERE id=%s AND expires>%s", (h, now))
    if not row:
        return None
    if now - row["last_seen"] > 300:  # sliding expiry, written at most every 5 minutes
        life = config.REMEMBER_DAYS * 86400 if row["remember"] else config.SESSION_HOURS * 3600
        db.run("UPDATE sessions SET last_seen=%s, expires=%s WHERE id=%s", (now, now + life, h))
    accs = db.q("SELECT email, secret FROM session_accounts WHERE session_id=%s ORDER BY position, email", (h,))
    return Session(h, key, row, {a["email"]: a["secret"] for a in accs})


def add_account(s, email, password):
    pos = len(s.accounts)
    db.run("REPLACE INTO session_accounts (session_id, email, secret, position) VALUES (%s,%s,%s,%s)",
           (s.id, email, _enc(s.key, s.id, email, password), pos))


def update_secret(s, email, password):
    """After a password change: store the new password for this sign-in (same position in the account list)."""
    db.run("UPDATE session_accounts SET secret=%s WHERE session_id=%s AND email=%s", (_enc(s.key, s.id, email, password), s.id, email))


def revoke_others(s, email):
    """After a password change: end every OTHER ZMail sign-in that uses this mailbox. Returns how many."""
    n = db.run("DELETE sa FROM session_accounts sa JOIN sessions x ON x.id=sa.session_id WHERE x.primary_email=%s AND x.id<>%s", (email, s.id))
    n2 = db.run("DELETE FROM sessions WHERE primary_email=%s AND id<>%s", (email, s.id))
    n3 = db.run("DELETE FROM session_accounts WHERE email=%s AND session_id<>%s", (email, s.id))   # added as an extra account elsewhere
    _drop_sso_tokens()
    return n2 + n3


def remove_account(s, email):
    db.run("DELETE FROM session_accounts WHERE session_id=%s AND email=%s", (s.id, email))


def _drop_sso_tokens(session_id=None):
    """I-02: an SSO sign-in's mail secret ends with the sign-in (one session, or every one that no longer exists)."""
    try:
        if session_id:
            db.run("DELETE FROM vmail.webmail_tokens WHERE session_id=%s", (session_id,))
        else:
            db.run("DELETE t FROM vmail.webmail_tokens t LEFT JOIN sessions s ON s.id = t.session_id WHERE s.id IS NULL")
    except Exception:  # noqa: BLE001 - migration 0020 not applied: there are no tokens
        pass


def destroy(s):
    db.run("DELETE FROM session_accounts WHERE session_id=%s", (s.id,))
    db.run("DELETE FROM sessions WHERE id=%s", (s.id,))
    _drop_sso_tokens(s.id)


def accounts_now(session_id):
    """The sign-in's mailboxes as stored now, or None when it has ended (signed out, expired, revoked)."""
    if not db.one("SELECT 1 AS ok FROM sessions WHERE id=%s AND expires>%s", (session_id, int(time.time()))):
        return None
    return {r["email"] for r in db.q("SELECT email FROM session_accounts WHERE session_id=%s", (session_id,))}


def purge_expired():
    now = int(time.time())
    db.run("DELETE sa FROM session_accounts sa JOIN sessions s ON s.id=sa.session_id WHERE s.expires<=%s", (now,))
    db.run("DELETE FROM sessions WHERE expires<=%s", (now,))
    _drop_sso_tokens()


def get_settings(email):
    r = db.one("SELECT data FROM user_settings WHERE email=%s", (email,))
    return json.loads(r["data"]) if r else {}


def put_settings(email, data):
    db.run("REPLACE INTO user_settings (email, data, updated) VALUES (%s,%s,%s)", (email, json.dumps(data), int(time.time())))
