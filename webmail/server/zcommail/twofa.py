# SPDX-License-Identifier: GPL-3.0-or-later
"""Two-step sign-in for mailbox users (roadmap M-04): TOTP (RFC 6238, any authenticator app) + one-time recovery codes.

Table zcommail.user_2fa (migration 0005). The webmail sign-in asks for a code once the password is right; mail apps
are not affected (they use the mailbox password or, better, an app password).
"""
import base64
import hashlib
import hmac
import json
import secrets
import struct
import subprocess
import time
import urllib.parse

from . import db



def _issuer():
    """The app name people see (panel Branding, else the mail domain): what the authenticator app lists."""
    from .main import brand   # late: main imports this module
    return brand()["app"]
RECOVERY_ALPHABET = "abcdefghjkmnpqrstuvwxyz23456789"


def _hotp(secret_b32, step):
    key = base64.b32decode(secret_b32 + "=" * (-len(secret_b32) % 8))
    h = hmac.new(key, struct.pack(">Q", step), hashlib.sha1).digest()
    o = h[19] & 0x0F
    return "%06d" % ((struct.unpack(">I", h[o:o + 4])[0] & 0x7FFFFFFF) % 1000000)


def _row(email):
    try:
        return db.one("SELECT * FROM user_2fa WHERE email = %s", (email,))
    except Exception:  # noqa: BLE001 - migration 0005 not applied: nobody has 2FA
        return None


def enabled(email):
    r = _row(email)
    return bool(r and r["enabled"])


def status(email):
    r = _row(email)
    left = len(json.loads(r["recovery"] or "[]")) if r and r["enabled"] else 0
    return {"enabled": bool(r and r["enabled"]), "since": int(r["created"].timestamp()) if r and r["enabled"] else 0, "recovery_left": left}


def qr_svg(text):
    try:
        r = subprocess.run(["qrencode", "-t", "SVG", "-m", "2", "-s", "6", "-o", "-", text], capture_output=True, timeout=10)
        return r.stdout.decode() if r.returncode == 0 else ""
    except (OSError, subprocess.TimeoutExpired):
        return ""


def start(email):
    """A new, not yet active secret (replaces an unconfirmed one). Returns what the user scans or types."""
    if enabled(email):
        raise ValueError("Two-step sign-in is already on")
    secret = base64.b32encode(secrets.token_bytes(20)).decode().rstrip("=")
    db.run("REPLACE INTO user_2fa (email, secret, enabled, last_step, recovery) VALUES (%s, %s, 0, 0, '[]')", (email, secret))
    iss = _issuer()
    uri = "otpauth://totp/%s?%s" % (urllib.parse.quote("%s:%s" % (iss, email)),
                                    urllib.parse.urlencode({"secret": secret, "issuer": iss, "digits": 6, "period": 30}))
    return {"secret": " ".join(secret[i:i + 4] for i in range(0, len(secret), 4)), "uri": uri, "qr": qr_svg(uri)}


def _check_totp(r, code):
    """The matched time step (newer than the last one used, so a code works once) or 0."""
    code = "".join(c for c in code if c.isdigit())
    if len(code) != 6:
        return 0
    now = int(time.time()) // 30
    for step in (now - 1, now, now + 1):
        if step > int(r["last_step"]) and hmac.compare_digest(_hotp(r["secret"], step), code):
            return step
    return 0


def _hash(code):
    return hashlib.sha256(code.replace("-", "").replace(" ", "").lower().encode()).hexdigest()


def confirm(email, code):
    r = _row(email)
    if not r or r["enabled"]:
        raise ValueError("Start the setup again")
    step = _check_totp(r, code)
    if not step:
        raise ValueError("That code is not right. Check the time on your phone and try the newest code.")
    codes = ["-".join("".join(secrets.choice(RECOVERY_ALPHABET) for _ in range(4)) for _ in range(2)) for _ in range(10)]
    db.run("UPDATE user_2fa SET enabled = 1, last_step = %s, recovery = %s, created = NOW() WHERE email = %s",
           (step, json.dumps([_hash(c) for c in codes]), email))
    return codes


def verify(email, code):
    """True for a right authenticator code or an unused recovery code (which is then used up)."""
    r = _row(email)
    if not r or not r["enabled"] or not code:
        return False
    step = _check_totp(r, code)
    if step:
        # only the first request with this step wins (a replayed code fails)
        return bool(db.run("UPDATE user_2fa SET last_step = %s WHERE email = %s AND last_step < %s", (step, email, step)))
    codes = json.loads(r["recovery"] or "[]")
    h = _hash(code)
    if h in codes:
        codes.remove(h)
        return bool(db.run("UPDATE user_2fa SET recovery = %s WHERE email = %s AND recovery = %s", (json.dumps(codes), email, r["recovery"])))
    return False


def disable(email):
    db.run("DELETE FROM user_2fa WHERE email = %s", (email,))
