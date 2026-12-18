# SPDX-License-Identifier: GPL-3.0-or-later
"""HTTP API (FastAPI), mounted by nginx at /app/api/. Run: uvicorn zcommail.main:app --host 127.0.0.1 --port 8095"""
import asyncio
import base64
import hashlib
import html as htmllib
import json
import re
import secrets
import threading
import time
import urllib.parse
from typing import List, Optional

from fastapi import Depends, FastAPI, HTTPException, Request, Response
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import HTMLResponse, JSONResponse, RedirectResponse, StreamingResponse
from pydantic import BaseModel

from . import __version__, autoconfig, auth, twofa, calendars, compose, config, contacts, dav, db, events, icons, imap, lists, mime, push, scheduled, secure, sieve, smime, sso

app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None)
API = "/app/api"
app.include_router(autoconfig.router, prefix=API)  # M-10: client auto-setup (public, no secrets)
COOKIE_PATH = "/app/"


# ── plumbing ────────────────────────────────────────────────────────

def client_ip(request: Request):
    return request.headers.get("x-real-ip") or (request.client.host if request.client else "?")


@app.middleware("http")
async def guard(request: Request, call_next):
    # CSRF: every state-changing call must carry X-ZM (a custom header forces a CORS preflight, which we never allow),
    # on top of the SameSite=Strict cookie. Outlook's autodiscover POST is exempt: it uses no cookie and changes nothing.
    # The mailing-list links (one-click unsubscribe, join confirmation) are exempt too: no cookie, a signed token per member.
    if request.method not in ("GET", "HEAD", "OPTIONS") and request.headers.get("x-zm") != "1" \
            and request.url.path not in (API + "/autodiscover", API + "/lists/u", API + "/lists/confirm",
                                         API + "/secure/code", API + "/secure/verify", API + "/secure/reply"):
        return JSONResponse({"detail": "Missing request header"}, status_code=403)
    resp = await call_next(request)
    resp.headers.setdefault("Cache-Control", "no-store")
    return resp


def session(request: Request):
    s = auth.load(request.cookies.get(config.COOKIE_NAME))
    if s is None:
        raise HTTPException(401, "Please sign in")
    return s


def account(acct: str, s=Depends(session)):
    acct = acct.lower()
    if acct not in s.accounts:
        raise HTTPException(403, "This account is not added in this app")
    return s, acct


def mail_errors(fn):
    """Run an IMAP operation, mapping connection/auth problems to clear HTTP errors."""
    try:
        return fn()
    except imap.NotFound:
        raise HTTPException(404, "Message not found (it may have been moved or deleted)")
    except imap.LoginError:
        raise HTTPException(401, "The password for this account was changed. Sign in again.")
    except (imap.IMAPClientError, OSError) as e:
        raise HTTPException(502, "Mail server error: %s" % str(e)[:200])


def display_names(emails):
    if not emails:
        return {}
    try:
        rows = db.q("SELECT username, name FROM vmail.mailbox WHERE username IN (%s)" % ",".join(["%s"] * len(emails)), tuple(emails))
        return {r["username"]: r["name"] for r in rows}
    except Exception:
        return {}


def me_payload(s):
    names = display_names(s.accounts)
    settings = auth.get_settings(s.primary)
    own = settings.get("names") or {}
    return {
        "version": __version__,
        "primary": s.primary,
        "accounts": [{"email": e, "name": own.get(e) or names.get(e) or e.split("@")[0]} for e in s.accounts],
        "sendAs": send_as_list(s),
        "settings": settings,
        "secureSend": secure.available(),   # S-05a: "Send securely" in compose
    }


def send_as_list(s):
    """Shared mailboxes the signed-in accounts may send as (vmail.zcom_shared_access, managed in /admin)."""
    if not s.accounts:
        return []
    try:
        rows = db.q("SELECT a.mailbox, a.member, m.name FROM vmail.zcom_shared_access a LEFT JOIN vmail.mailbox m ON m.username=a.mailbox"
                    " WHERE a.can_send=1 AND a.member IN (%s) ORDER BY a.mailbox" % ",".join(["%s"] * len(s.accounts)), tuple(s.accounts))
    except Exception:  # noqa: BLE001  (sharing not set up: no send-as)
        return []
    try:   # alias / group addresses (M-07)
        rows = list(rows) + list(db.q("SELECT s.address AS mailbox, s.member, a.name FROM vmail.send_as s LEFT JOIN vmail.alias a ON a.address=s.address"
                                      " WHERE s.member IN (%s) ORDER BY s.address" % ",".join(["%s"] * len(s.accounts)), tuple(s.accounts)))
    except Exception:  # noqa: BLE001  (migration 0007 not applied)
        pass
    out, seen = [], set()
    for r in rows:
        if r["mailbox"] not in seen and r["mailbox"] not in s.accounts:
            seen.add(r["mailbox"])
            out.append({"email": r["mailbox"], "name": r["name"] or r["mailbox"].split("@")[0], "via": r["member"]})
    return out


def check_send_as(acct, send_as):
    """403 unless acct was granted send-as for this shared mailbox."""
    if not db.one("SELECT 1 AS ok FROM vmail.zcom_shared_access WHERE mailbox=%s AND member=%s AND can_send=1", (send_as, acct)):
        try:
            alias = db.one("SELECT 1 AS ok FROM vmail.send_as WHERE address=%s AND member=%s", (send_as, acct))
        except Exception:  # noqa: BLE001
            alias = None
        if not alias:
            raise HTTPException(403, "You are not allowed to send as %s" % send_as)
        r = db.one("SELECT name FROM vmail.alias WHERE address=%s", (send_as,))
        return (r or {}).get("name") or ""
    r = db.one("SELECT name FROM vmail.mailbox WHERE username=%s", (send_as,))
    return (r or {}).get("name") or ""


def sender_name(s, acct):
    own = (auth.get_settings(s.primary).get("names") or {}).get(acct)
    return own or display_names([acct]).get(acct) or ""


# ── sign in / out, accounts ─────────────────────────────────────────

class LoginIn(BaseModel):
    email: str
    password: str
    remember: bool = False
    code: str = ""        # two-step sign-in code, when the mailbox has it on (M-04)


def _second_step(email, code, ip):
    """After the right password: the authenticator (or recovery) code, for mailboxes with two-step sign-in on."""
    if not twofa.enabled(email):
        return
    if not code.strip():
        raise HTTPException(428, "Enter the 6-digit code from your authenticator app")
    if not twofa.verify(email, code):
        auth.record_attempt(email, ip, False)
        auth.log("failed-2fa", email, ip)
        raise HTTPException(401, "That code is not right")


def _verify(email, password, ip):
    if not auth.domain_allowed(email):
        raise HTTPException(403, "Only %s mailboxes can be used here" % config.BRAND["org"])
    if auth.blocked(email, ip):
        auth.log("blocked", email, ip)
        raise HTTPException(429, "Too many failed attempts. Wait 15 minutes and try again.")
    try:
        imap.connect(email, password).logout()
    except imap.LoginError:
        auth.record_attempt(email, ip, False)
        auth.log("failed", email, ip)
        raise HTTPException(401, "Wrong email address or password")
    except Exception:
        raise HTTPException(503, "The mail server is not reachable right now")
    if _is_app_password(email, password):   # M-04: app passwords are for mail apps, never for this sign-in
        auth.record_attempt(email, ip, False)
        auth.log("failed", email, ip)
        raise HTTPException(401, "That is an app password. Sign in here with your mailbox password.")
    auth.record_attempt(email, ip, True)


# ── app passwords (M-04): one password per mail app, checked by Dovecot's second passdb (SHA-256 in vmail) ──────
APP_PW_MAX = 20


def _is_app_password(email, password):
    try:
        return db.one("SELECT 1 AS x FROM vmail.app_passwords WHERE username = %s AND secret_hash = SHA2(%s, 256)",
                      (email, password)) is not None
    except Exception:  # noqa: BLE001 - table missing (migration 0004 not applied): no app passwords exist
        return False


class CodeIn(BaseModel):
    code: str


@app.get(API + "/a/{acct}/2fa")
def twofa_status(sa=Depends(account)):
    return twofa.status(sa[1])


@app.post(API + "/a/{acct}/2fa/start")
def twofa_start(sa=Depends(account)):
    try:
        return twofa.start(sa[1])
    except ValueError as e:
        raise HTTPException(400, str(e))


@app.post(API + "/a/{acct}/2fa/confirm")
def twofa_confirm(body: CodeIn, request: Request, sa=Depends(account)):
    try:
        codes = twofa.confirm(sa[1], body.code)
    except ValueError as e:
        raise HTTPException(400, str(e))
    auth.log("2fa-on", sa[1], client_ip(request))
    return {"ok": True, "recovery": codes}


@app.post(API + "/a/{acct}/2fa/disable")
def twofa_disable(body: CodeIn, request: Request, sa=Depends(account)):
    if not twofa.verify(sa[1], body.code):
        raise HTTPException(400, "That code is not right")
    twofa.disable(sa[1])
    auth.log("2fa-off", sa[1], client_ip(request))
    return {"ok": True}


# ── quarantine (M-01): the user's own refused-as-spam mail; a release is done by gencore-quarantine within a minute ──
@app.get(API + "/a/{acct}/quarantine")
def quarantine_list(sa=Depends(account)):
    try:
        rows = db.q("SELECT id, sender, subject, score, ts, preview, release_req FROM emailpanel.quarantine "
                    "WHERE rcpt = %s AND state = 'held' ORDER BY ts DESC LIMIT 200", (sa[1],))
    except Exception:  # noqa: BLE001 - migration 0006 not applied yet
        rows = []
    for r in rows:
        r["score"] = float(r["score"])
    return {"items": rows}


@app.post(API + "/a/{acct}/quarantine/{qid}/release")
def quarantine_release(qid: int, request: Request, sa=Depends(account)):
    if not db.run("UPDATE emailpanel.quarantine SET release_req = 1 WHERE id = %s AND rcpt = %s AND state = 'held'", (qid, sa[1])):
        raise HTTPException(404, "That message is no longer in the quarantine")
    auth.log("quarantine-release", sa[1], client_ip(request), "id=%d" % qid)
    return {"ok": True}


class AppPasswordIn(BaseModel):
    name: str


@app.get(API + "/a/{acct}/app-passwords")
def app_passwords(sa=Depends(account)):
    _, acct = sa
    if not config.APP_PASSWORDS:
        return {"items": [], "max": APP_PW_MAX, "enabled": False}
    rows = db.q("SELECT id, name, UNIX_TIMESTAMP(created) AS created FROM vmail.app_passwords WHERE username = %s ORDER BY id", (acct,))
    return {"items": rows, "max": APP_PW_MAX, "enabled": True}


@app.post(API + "/a/{acct}/app-passwords")
def app_password_new(body: AppPasswordIn, request: Request, sa=Depends(account)):
    _, acct = sa
    if not config.APP_PASSWORDS:
        raise HTTPException(400, "App passwords are not available on this server yet")
    name = " ".join(body.name.split())[:100]
    if not name:
        raise HTTPException(400, "Give it a name, for example the device or app")
    n = db.one("SELECT COUNT(*) AS n FROM vmail.app_passwords WHERE username = %s", (acct,))["n"]
    if n >= APP_PW_MAX:
        raise HTTPException(400, "You have %d app passwords: remove one you no longer use first" % APP_PW_MAX)
    alphabet = "abcdefghjkmnpqrstuvwxyz23456789"   # no 0/o, 1/l/i: easy to type on a phone
    secret = "-".join("".join(secrets.choice(alphabet) for _ in range(5)) for _ in range(4))
    db.run("INSERT INTO vmail.app_passwords (username, name, secret_hash) VALUES (%s, %s, SHA2(%s, 256))", (acct, name, secret))
    auth.log("app-password-new", acct, client_ip(request))
    return {"ok": True, "name": name, "password": secret}


@app.delete(API + "/a/{acct}/app-passwords/{pid}")
def app_password_delete(pid: int, request: Request, sa=Depends(account)):
    _, acct = sa
    if not db.run("DELETE FROM vmail.app_passwords WHERE id = %s AND username = %s", (pid, acct)):
        raise HTTPException(404, "No such app password")
    auth.log("app-password-delete", acct, client_ip(request))
    return {"ok": True}


class SmimeIn(BaseModel):
    p12: str
    password: str = ""


@app.get(API + "/a/{acct}/smime")
def smime_status(sa=Depends(account)):
    _, acct = sa
    return smime.status(acct)


@app.post(API + "/a/{acct}/smime")
def smime_upload(body: SmimeIn, request: Request, sa=Depends(account)):
    _, acct = sa
    try:
        st = smime.upload(acct, body.p12, body.password)
    except smime.SmimeError as e:
        raise HTTPException(400, str(e))
    auth.log("smime-add", acct, client_ip(request))
    return st


@app.delete(API + "/a/{acct}/smime")
def smime_delete(request: Request, sa=Depends(account)):
    _, acct = sa
    smime.remove(acct)
    auth.log("smime-remove", acct, client_ip(request))
    return {"ok": True}


@app.post(API + "/a/{acct}/smime/known")
def smime_known(body: dict, sa=Depends(account)):
    """Which of these addresses we can encrypt to (compose shows who is missing)."""
    _, acct = sa
    addrs = [str(a).strip().lower() for a in (body.get("addresses") or [])][:100]
    have = smime.known([a for a in addrs if "@" in a])
    return {"known": sorted(have), "own": smime.status(acct).get("has", False)}


_brand_cache = {"ts": 0.0, "v": None}


@app.get(API + "/brand")
def brand():
    # public: the sign-in page needs the name before anyone signs in. config.ini [brand] gives the defaults; the
    # panel's Branding page (emailpanel.branding, M-14) overrides them. Cached for 30 s.
    if _brand_cache["v"] is not None and time.time() - _brand_cache["ts"] < 30:
        return _brand_cache["v"]
    out = dict(config.BRAND)
    try:
        rows = {r["k"]: r["v"] for r in db.q("SELECT k, v FROM emailpanel.branding WHERE k IN ('app_name', 'org_name', 'support_email', 'logo', 'color')")}
    except Exception:  # noqa: BLE001  (migration 0008 not applied, or no grant)
        rows = {}
    for k, key in (("app_name", "app"), ("org_name", "org"), ("support_email", "support")):
        if (rows.get(k) or "").strip():
            out[key] = rows[k].strip()
    if not (rows.get("app_name") or "").strip() and (rows.get("org_name") or "").strip() and not config.BRAND_APP_SET:
        out["app"] = out["org"] + " Mail"   # an organisation name given on the Branding page names the app too
    if (rows.get("logo") or "").startswith("data:image/"):
        out["logo"] = rows["logo"]
    if re.fullmatch(r"#[0-9a-fA-F]{6}", rows.get("color") or ""):
        out["color"] = rows["color"]
    _brand_cache.update(ts=time.time(), v=out)
    return out


_MANIFESTS = {   # the installed app's name comes from the branding, so it is built here (nginx sends both paths)
    "next": {"id": "/app-next/", "start_url": "/app-next/", "scope": "/app-next/", "display": "standalone",
             "background_color": "#f5f7fb", "theme_color": "#0054a6", "base": "/app-next/icons/",
             "shortcuts": [("New message", "/app-next/#compose"), ("Calendar", "/app-next/#/calendar")]},
    "old": {"id": "/app/", "start_url": "/app/", "scope": "/app/", "display": "standalone", "orientation": "any",
            "background_color": "#f6f8fc", "theme_color": "#f6f8fc", "base": "/app/icons/", "shortcuts": []},
}


@app.get(API + "/manifest/{which}")
def manifest(which: str):
    m = _MANIFESTS.get(which)
    if not m:
        raise HTTPException(404, "no such manifest")
    b = brand()
    base = m["base"]
    out = {k: v for k, v in m.items() if k not in ("base", "shortcuts")}
    out.update(name=b["app"], short_name=b["app"] if len(b["app"]) <= 15 else b["org"][:15],
               description="%s mail, calendar and contacts" % b["org"],
               icons=[{"src": base + "icon-192.png", "sizes": "192x192", "type": "image/png", "purpose": "any"},
                      {"src": base + "icon-512.png", "sizes": "512x512", "type": "image/png", "purpose": "any"},
                      {"src": base + "maskable-512.png", "sizes": "512x512", "type": "image/png", "purpose": "maskable"}])
    if m["shortcuts"]:
        out["shortcuts"] = [{"name": n, "url": u, "icons": [{"src": base + "icon-192.png", "sizes": "192x192"}]}
                            for n, u in m["shortcuts"]]
    return Response(json.dumps(out), media_type="application/manifest+json", headers={"Cache-Control": "no-cache"})


@app.post(API + "/login")
def login(body: LoginIn, request: Request, response: Response):
    email, ip = body.email.strip().lower(), client_ip(request)
    _verify(email, body.password, ip)
    _second_step(email, body.code, ip)
    _upgrade_hash(email, body.password, ip)
    cookie, life = auth.create(email, body.password, ip, request.headers.get("user-agent"), body.remember)
    auth.log("login", email, ip)
    response.set_cookie(config.COOKIE_NAME, cookie, max_age=life if body.remember else None, httponly=True,
                        secure=True, samesite="strict", path=COOKIE_PATH)
    return me_payload(auth.load(cookie))


# ── single sign-on (I-02): OpenID Connect; the identity provider checks the person, Dovecot gets a per-sign-in secret ──
SSO_COOKIE = "zm_sso"


def _sso_redirect_uri():
    from gencore_site import SITE
    return "https://%s%s/sso/callback" % (SITE["HOSTNAME"], API)


def _sso_next(v):
    v = v or "/app-next/"
    return v if re.fullmatch(r"/app(-next)?/[A-Za-z0-9/_\-.]*", v) and "//" not in v and ".." not in v else "/app-next/"


@app.get(API + "/sso")
def sso_info():
    s = sso.settings()
    return {"on": sso.enabled(s), "label": sso.label(s) if sso.enabled(s) else ""}


@app.get(API + "/sso/start")
def sso_start(request: Request, next: str = ""):
    try:
        url, browser = sso.start(_sso_redirect_uri(), _sso_next(next))
    except sso.SSOError as e:
        return RedirectResponse(_sso_next(next) + "?sso_error=" + urllib.parse.quote(str(e)), status_code=303)
    r = RedirectResponse(url, status_code=303)
    r.set_cookie(SSO_COOKIE, browser, max_age=sso.STATE_LIFE, httponly=True, secure=True, samesite="lax", path=API + "/sso/")
    return r


@app.get(API + "/sso/callback")
def sso_callback(request: Request, code: str = "", state: str = "", error: str = "", error_description: str = ""):
    ip = client_ip(request)
    nxt = "/app-next/"
    try:
        if error:
            raise sso.SSOError("The identity provider did not sign you in: %s" % (error_description or error)[:200])
        email, nxt = sso.finish(_sso_redirect_uri(), code, state, request.cookies.get(SSO_COOKIE, ""))
        nxt = _sso_next(nxt)
        if not auth.domain_allowed(email) or not db.one("SELECT 1 AS x FROM vmail.mailbox WHERE username = %s AND active = 1", (email,)):
            auth.log("failed-sso", email, ip)
            raise sso.SSOError("There is no mailbox for %s here" % email)
        token = secrets.token_urlsafe(32)
        cookie, life = auth.create(email, token, ip, request.headers.get("user-agent"), False)
        sess = auth.load(cookie)
        db.run("INSERT INTO vmail.webmail_tokens (username, secret_hash, session_id, created) VALUES (%s, SHA2(%s, 256), %s, %s)",
               (email, token, sess.id, int(time.time())))
        try:
            imap.connect(email, token).logout()
        except Exception:  # noqa: BLE001
            auth.destroy(sess)
            raise sso.SSOError("The mail server does not accept single sign-on yet. Ask IT, or sign in with your password.")
        auth.log("login-sso", email, ip)
    except sso.SSOError as e:
        r = RedirectResponse(nxt + "?sso_error=" + urllib.parse.quote(str(e)), status_code=303)
        r.delete_cookie(SSO_COOKIE, path=API + "/sso/")
        return r
    r = RedirectResponse(nxt, status_code=303)
    r.delete_cookie(SSO_COOKIE, path=API + "/sso/")
    r.set_cookie(config.COOKIE_NAME, cookie, httponly=True, secure=True, samesite="strict", path=COOKIE_PATH)
    return r


@app.post(API + "/logout")
def logout(response: Response, s=Depends(session)):
    imap.drop_session(s.id)
    events.drop_session(s.id)
    try:
        push.drop_session(s.id)
    except Exception:  # noqa: BLE001  (push not set up yet)
        pass
    auth.destroy(s)
    response.delete_cookie(config.COOKIE_NAME, path=COOKIE_PATH)
    return {"ok": True}


@app.get(API + "/push/key")
def push_key(s=Depends(session)):
    k = push.public_key()
    if not k:
        raise HTTPException(503, "Push notifications are not set up on the server yet")
    return {"key": k}


@app.post(API + "/push/subscribe")
async def push_subscribe(request: Request, s=Depends(session)):
    body = await request.json()
    try:
        n = push.subscribe(s, body.get("subscription"), request.headers.get("user-agent", ""))
    except ValueError as e:
        raise HTTPException(400, str(e))
    return {"ok": True, "accounts": n}


@app.post(API + "/push/unsubscribe")
async def push_unsubscribe(request: Request, s=Depends(session)):
    body = await request.json()
    push.unsubscribe(s, body.get("endpoint") or "")
    return {"ok": True}


@app.get(API + "/me")
def me(s=Depends(session)):
    return me_payload(s)


class SettingsIn(BaseModel):
    settings: dict


# A signature picture that points into one of the user's own messages (…/cid?folder=…&uid=…&cid=…) breaks as soon as
# that message is moved or deleted, and an app window opened before a fix can write such a link back. So every save
# turns those links into embedded data: pictures, which the send code attaches inline.
_SIG_IMG = re.compile(r'src="(?:https?://[^/"]+)?/app/api/a/([^/"]+)/cid\?([^"]+)"')


def _embed_signature_images(s, value):
    done = {}

    def repl(m):
        acct = urllib.parse.unquote(m.group(1)).lower()
        q = urllib.parse.parse_qs(htmllib.unescape(m.group(2)))
        folder, uid, cid = (q.get(k, [""])[0] for k in ("folder", "uid", "cid"))
        if acct not in s.accounts or not (folder and uid.isdigit() and cid):
            return m.group(0)
        key = (acct, folder, uid, cid)
        if key not in done:
            try:
                with imap.use(s, acct) as c:
                    data, ctype, _name = imap.part(c, folder, int(uid), cid=cid, acct=acct)
                ok = _SAFE_INLINE.match(ctype) and 0 < len(data) <= 300_000
                done[key] = 'src="data:%s;base64,%s"' % (ctype, base64.b64encode(data).decode()) if ok else m.group(0)
            except Exception:  # noqa: BLE001  (leave the link as it was)
                done[key] = m.group(0)
        return done[key]

    def walk(v):
        if isinstance(v, str):
            return _SIG_IMG.sub(repl, v) if "/cid?" in v else v
        if isinstance(v, dict):
            return {k: walk(x) for k, x in v.items()}
        if isinstance(v, list):
            return [walk(x) for x in v]
        return v
    return walk(value)


@app.put(API + "/settings")
def put_settings(body: SettingsIn, s=Depends(session)):
    if len(str(body.settings)) > 1_000_000:
        raise HTTPException(413, "Settings too large")
    data = dict(body.settings)
    old = auth.get_settings(s.primary)
    # The admin panel can replace a signature; it records sha256 of the signature it replaced in sigPrev. A window
    # opened before that still holds the old one and sends it back with any settings change: keep IT's version then.
    prev = dict(old.get("sigPrev") or {})
    if isinstance(data.get("signatures"), dict):
        sigs, stored = dict(data["signatures"]), old.get("signatures") or {}
        for acct, h in list(prev.items()):
            cur, srv = sigs.get(acct), stored.get(acct)
            cur_html = cur.get("html", "") if isinstance(cur, dict) else ""
            if not isinstance(srv, dict) or cur_html == srv.get("html", ""):
                continue
            if hashlib.sha256(cur_html.encode()).hexdigest() == h:
                sigs[acct] = srv                    # stale window: keep the signature IT set
            else:
                prev.pop(acct, None)                # the user changed it on purpose: theirs wins from now on
        data["signatures"] = _embed_signature_images(s, sigs)
    data["sigPrev"] = prev                          # server-managed, never taken from the client
    data["recent"] = old.get("recent") or []        # maintained by the server on send
    auth.put_settings(s.primary, data)
    return {"ok": True}


class AccountIn(BaseModel):
    email: str
    password: str
    code: str = ""


class PasswordIn(BaseModel):
    email: str
    current: str
    new: str


# M-05: the server's password policy (panel → Policies), the same rules as panel/functions.php password_problem().
_PW_DEFAULTS = {"pw_min_length": 8, "pw_kinds": 3, "pw_passphrase_length": 12, "pw_block_name": 1, "pw_block_common": 1}
_PW_COMMON = {"password", "password1", "password123", "passw0rd", "12345678", "123456789", "1234567890", "qwerty123",
              "qwertyuiop", "admin123", "administrator", "welcome1", "welcome123", "letmein1", "iloveyou", "abc12345",
              "abcd1234", "11111111", "00000000", "pakistan", "pakistan123", "karachi123", "lahore123", "changeme",
              "changeme1", "zcom1234", "gencore1", "gencore123", "p@ssw0rd"}


def _pw_policy():
    p = dict(_PW_DEFAULTS)
    try:
        for r in db.q("SELECT k, v FROM emailpanel.password_policy"):
            if r["k"] in p:
                p[r["k"]] = int(r["v"])
    except Exception:
        pass   # no view yet (older install): the defaults
    p["pw_min_length"] = max(8, min(64, p["pw_min_length"]))
    p["pw_kinds"] = max(0, min(4, p["pw_kinds"]))
    return p


def _password_problem(email, current, new):
    """Why the new password is not allowed ('' = fine)."""
    p = _pw_policy()
    if len(new) < p["pw_min_length"]:
        return "The new password must be at least %d characters." % p["pw_min_length"]
    if len(new) > 128:
        return "The new password is too long (128 characters at most)."
    if new == current:
        return "The new password must be different from the current one."
    if new.strip() != new:
        return "The new password cannot start or end with a space."
    kinds = sum(bool(re.search(x, new)) for x in (r"[a-z]", r"[A-Z]", r"[0-9]", r"[^A-Za-z0-9]"))
    long_enough = p["pw_passphrase_length"] > 0 and len(new) >= p["pw_passphrase_length"]
    if not long_enough and kinds < p["pw_kinds"]:
        tail = " (or %d+ characters)" % max(p["pw_passphrase_length"], p["pw_min_length"]) if p["pw_passphrase_length"] > 0 else ""
        return "Use at least %d of: lowercase, capitals, numbers, symbols%s." % (p["pw_kinds"], tail)
    local = email.split("@", 1)[0].lower().replace(".", "")
    if p["pw_block_name"] and len(local) >= 3 and local in new.lower().replace(".", ""):
        return "The new password must not contain your email name."
    if p["pw_block_common"] and (new.lower() in _PW_COMMON or len(set(new)) < 4):
        return "That password is too easy to guess. Use a longer mix of words, numbers or symbols."
    return ""


_ARGON2 = None


def _hash_password(password):
    """Dovecot {ARGON2ID} hash (same parameters as the panel: 19 MiB, 2 passes, about 20 ms)."""
    global _ARGON2
    if _ARGON2 is None:
        import argon2
        _ARGON2 = argon2.PasswordHasher(time_cost=2, memory_cost=19456, parallelism=1)
    return "{ARGON2ID}" + _ARGON2.hash(password)


def _directory_account(email):
    """I-01: the password of this mailbox is checked against the organisation's directory (LDAP / AD)."""
    try:
        r = db.one("SELECT scheme FROM vmail.mailbox_pw_scheme WHERE username=%s", (email,))
        return bool(r and r["scheme"] == "LDAP")
    except Exception:  # noqa: BLE001
        return False


def _upgrade_hash(email, password, ip):
    """F-09: after a verified sign-in, replace an old {SSHA512} hash. Never blocks the sign-in.
    The webmail sees only the scheme name (view vmail.mailbox_pw_scheme), never the hash itself."""
    try:
        r = db.one("SELECT scheme FROM vmail.mailbox_pw_scheme WHERE username=%s", (email,))
        if r and r["scheme"] not in ("{ARGON2ID", "LDAP"):   # I-01: a directory password is never stored here
            if db.run("UPDATE vmail.mailbox SET password=%s WHERE username=%s AND active=1", (_hash_password(password), email)) == 1:
                auth.log("password-rehashed", email, ip, "from=%s}" % r["scheme"].lstrip("{"))
    except Exception:
        auth.log("password-rehash-failed", email, ip)


def _pw_policy_text(p):
    t = "At least %d characters" % p["pw_min_length"]
    if p["pw_kinds"] > 0:
        t += ", with %d of: lowercase, capitals, numbers, symbols" % p["pw_kinds"]
        if p["pw_passphrase_length"] > 0:
            t += " (or %d+ characters)" % max(p["pw_passphrase_length"], p["pw_min_length"])
    return t + "."


@app.get(API + "/password-policy")
def password_policy(s=Depends(session)):
    p = _pw_policy()
    return {"min": p["pw_min_length"], "text": _pw_policy_text(p)}


@app.post(API + "/password")
def change_password(body: PasswordIn, request: Request, s=Depends(session)):
    email, ip = body.email.strip().lower(), client_ip(request)
    if email not in s.accounts:
        raise HTTPException(404, "That mailbox is not signed in here")
    if _directory_account(email):
        raise HTTPException(400, "This mailbox uses your organisation's sign-in. Change the password there "
                                 "(for example with Ctrl+Alt+Del on a work computer, or the company password page).")
    problem = _password_problem(email, body.current, body.new)
    if problem:
        raise HTTPException(400, problem)
    try:
        _verify(email, body.current, ip)
    except HTTPException as e:
        if e.status_code == 401:
            raise HTTPException(400, "The current password is not right")
        raise
    n = db.run("UPDATE vmail.mailbox SET password=%s, passwordlastchange=NOW(), modified=NOW() WHERE username=%s AND active=1",
               (_hash_password(body.new), email))
    if n != 1:
        raise HTTPException(500, "The password could not be changed. Nothing was changed.")
    try:
        imap.connect(email, body.new).logout()
    except Exception:
        auth.log("password-change-unverified", email, ip)
        raise HTTPException(500, "The password was changed but could not be checked. Sign in again with the new password; if that fails, contact IT.")
    auth.update_secret(s, email, body.new)
    others = auth.revoke_others(s, email)
    auth.log("password-changed", email, ip, "other_zmail_signins_ended=%d" % others)
    return {"ok": True, "signedOut": others}


@app.post(API + "/accounts")
def add_account(body: AccountIn, request: Request, s=Depends(session)):
    email = body.email.strip().lower()
    if email in s.accounts:
        raise HTTPException(409, "This account is already added")
    _verify(email, body.password, client_ip(request))
    _second_step(email, body.code, client_ip(request))
    auth.add_account(s, email, body.password)
    auth.log("account-added", email, client_ip(request), "by=%s" % s.primary)
    return me_payload(auth.load(request.cookies.get(config.COOKIE_NAME)))


@app.delete(API + "/accounts/{acct}")
def remove_account(acct: str, request: Request, s=Depends(session)):
    acct = acct.lower()
    if acct == s.primary:
        raise HTTPException(400, "The account you signed in with cannot be removed; sign out instead")
    auth.remove_account(s, acct)
    return me_payload(auth.load(request.cookies.get(config.COOKIE_NAME)))


# ── mailbox ─────────────────────────────────────────────────────────

@app.get(API + "/a/{acct}/folders")
def get_folders(sa=Depends(account)):
    s, acct = sa

    def run():
        # copies of mail sent with "Send later" go into Sent now that we can log in as this user
        for sid, raw in scheduled.pending_copies(acct):
            try:
                folder = imap.role_folder(c, "sent", create=True)
                c.append(folder, raw, flags=[b"\\Seen"], msg_time=None)
                scheduled.mark_copied(sid)
            except Exception:
                break
        return {"folders": imap.folders(c)}

    with imap.use(s, acct) as c:
        res = mail_errors(run)
    # A mailbox shared (or unshared) after this connection logged in is invisible to it: log in again, at most once a minute.
    try:
        granted = {r["mailbox"].lower() for r in db.q("SELECT mailbox FROM vmail.zcom_shared_access WHERE member=%s", (acct,))}
    except Exception:  # noqa: BLE001
        granted = None
    shown = {f["shared"].lower() for f in res["folders"] if f.get("shared")}
    if granted is not None and granted != shown and imap.age(s, acct) > 60:
        imap.reopen(s, acct)
        with imap.use(s, acct) as c:
            res = mail_errors(run)
    return res


_LABEL_OP = re.compile(r'(?i)\blabel:(?:"([^"]*)"|(\S+))')


def _with_label_ids(q, s):
    """label:Name (or label:"Two words") in the search box -> label:<keyword> from the user's label list."""
    if "label:" not in (q or "").lower():
        return q
    by_name = {}
    for lb in (auth.get_settings(s.primary).get("labels") or []):
        if isinstance(lb, dict) and imap.LABEL_RE.match(str(lb.get("id") or "")):
            by_name[str(lb.get("name") or "").strip().lower()] = lb["id"]
            by_name[lb["id"]] = lb["id"]
    return _LABEL_OP.sub(lambda m: "label:" + by_name.get((m.group(1) if m.group(1) is not None else m.group(2)).strip().lower(), "none"), q)


@app.get(API + "/a/{acct}/messages")
def get_messages(folder: str = "INBOX", page: int = 0, filter: str = "all", tab: str = "all", q: str = "", threads: int = 0, sa=Depends(account)):
    s, acct = sa
    if filter not in ("all", "unread", "flagged", "attach") or tab not in ("all", "focused", "other") or not 0 <= page < 10000:
        raise HTTPException(400, "Bad list parameters")
    with imap.use(s, acct) as c:
        q = _with_label_ids(q, s)
        res = mail_errors(lambda: imap.messages(c, folder, page, filter, tab, q, bool(threads)))
    if folder == imap.SNOOZED and res.get("items"):
        rows = db.q("SELECT uid, msgid, until_ts FROM snoozed WHERE acct=%s", (acct,))
        by_uid = {r["uid"]: r["until_ts"] for r in rows if r["uid"]}
        by_mid = {r["msgid"]: r["until_ts"] for r in rows if r["msgid"]}
        for it in res["items"]:
            t = by_uid.get(it["uid"]) or by_mid.get(it.get("msgid") or "")
            if t:
                it["snoozeUntil"] = t
    return res


class SnoozeIn(BaseModel):
    folder: str
    uids: list[int]
    until: int


@app.post(API + "/a/{acct}/snooze")
def post_snooze(body: SnoozeIn, sa=Depends(account)):
    """Move to Snoozed until `until` (unix time). Snoozing again inside Snoozed just changes the time."""
    s, acct = sa
    now = int(time.time())
    if not body.uids:
        return {"ok": True}
    if not now + 30 <= body.until <= now + 366 * 86400:
        raise HTTPException(400, "Pick a time in the future, up to a year ahead")

    def run():
        dest = imap.role_folder(c, "snoozed", create=True)
        if body.folder == dest:
            c.select_folder(dest)
            for uid, mid in imap.message_ids(c, body.uids).items():
                db.run("DELETE FROM snoozed WHERE acct=%s AND (uid=%s OR (msgid<>'' AND msgid=%s))", (acct, uid, mid))
                db.run("INSERT INTO snoozed (acct, uid, msgid, from_folder, until_ts, created) VALUES (%s,%s,%s,%s,%s,%s)",
                       (acct, uid, mid[:512], "INBOX", body.until, now))
            return {"ok": True, "to": dest}
        for _old, (new_uid, mid) in imap.move_tracked(c, body.folder, body.uids, dest).items():
            db.run("INSERT INTO snoozed (acct, uid, msgid, from_folder, until_ts, created) VALUES (%s,%s,%s,%s,%s,%s)",
                   (acct, new_uid, mid[:512], body.folder[:255], body.until, now))
        return {"ok": True, "to": dest}

    with imap.use(s, acct) as c:
        return mail_errors(run)


class UidsIn(BaseModel):
    uids: list[int]


@app.post(API + "/a/{acct}/unsnooze")
def post_unsnooze(body: UidsIn, sa=Depends(account)):
    s, acct = sa
    if not body.uids:
        return {"ok": True}

    def run():
        c.select_folder(imap.SNOOZED)
        mids = imap.message_ids(c, body.uids)
        c.move(body.uids, "INBOX")
        for uid, mid in mids.items():
            db.run("DELETE FROM snoozed WHERE acct=%s AND (uid=%s OR (msgid<>'' AND msgid=%s))", (acct, uid, mid))
        return {"ok": True}

    with imap.use(s, acct) as c:
        return mail_errors(run)


def _cid_url(acct, folder, uid):
    base = "%s/a/%s/cid?folder=%s&uid=%d&cid=" % (API, urllib.parse.quote(acct), urllib.parse.quote(folder, safe=""), uid)
    return lambda cid: base + urllib.parse.quote(cid, safe="") if cid else base


@app.get(API + "/a/{acct}/search")
def search_all(q: str, page: int = 0, filter: str = "all", sa=Depends(account)):
    """Search every folder of the account (From, To, Cc, Subject), newest first."""
    s, acct = sa
    q = q.strip()
    if not q or filter not in ("all", "unread", "flagged", "attach") or not 0 <= page < 10000:
        raise HTTPException(400, "Bad search")
    q = _with_label_ids(q, s)
    with imap.use(s, acct) as c:
        return mail_errors(lambda: imap.search_all(c, (s.id, acct, q, filter), q, filter, page))


@app.get(API + "/a/{acct}/conversation")
def get_conversation(folder: str, uids: str, sa=Depends(account)):
    s, acct = sa
    try:
        ids = [int(x) for x in uids.split(",") if x.strip()]
    except ValueError:
        raise HTTPException(400, "Bad uids")
    if not ids:
        raise HTTPException(400, "Bad uids")
    with imap.use(s, acct) as c:
        return {"items": mail_errors(lambda: imap.conversation(c, folder, ids))}


@app.get(API + "/a/{acct}/message")
def get_message(folder: str, uid: int, images: int = 0, peek: int = 0, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        return mail_errors(lambda: imap.message(c, folder, uid, not peek, bool(images), _cid_url(acct, folder, uid), acct))


_SAFE_INLINE = re.compile(r"^image/(png|jpe?g|gif|webp|bmp)$")


def _send_part(data, ctype, name, inline):
    disp = "inline" if inline else "attachment"
    fname = urllib.parse.quote(name.replace("\r", "").replace("\n", ""))
    headers = {
        "Content-Disposition": "%s; filename*=UTF-8''%s" % (disp, fname),
        "X-Content-Type-Options": "nosniff",
        "Content-Security-Policy": "default-src 'none'; sandbox",
        "Cache-Control": "private, max-age=3600",
    }
    return Response(content=data, media_type=ctype if inline else "application/octet-stream", headers=headers)


@app.get(API + "/a/{acct}/attachment")
def get_attachment(folder: str, uid: int, part: int, inline: int = 0, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        data, ctype, name = mail_errors(lambda: imap.part(c, folder, uid, idx=part, acct=acct))
    return _send_part(data, ctype, name, bool(inline) and (bool(_SAFE_INLINE.match(ctype)) or ctype == "application/pdf"))


@app.get(API + "/a/{acct}/cid")
def get_cid(folder: str, uid: int, cid: str, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        data, ctype, name = mail_errors(lambda: imap.part(c, folder, uid, cid=cid, acct=acct))
    if not _SAFE_INLINE.match(ctype):
        raise HTTPException(415, "Not an image")
    return _send_part(data, ctype, name, True)


class FlagsIn(BaseModel):
    folder: str
    uids: List[int]
    seen: Optional[bool] = None
    flagged: Optional[bool] = None
    addLabels: List[str] = []
    removeLabels: List[str] = []


@app.post(API + "/a/{acct}/flags")
def post_flags(body: FlagsIn, sa=Depends(account)):
    s, acct = sa
    if any(not imap.LABEL_RE.match(k) for k in body.addLabels + body.removeLabels):
        raise HTTPException(400, "Not a label")
    with imap.use(s, acct) as c:
        mail_errors(lambda: imap.set_flags(c, body.folder, body.uids, body.seen, body.flagged, body.addLabels, body.removeLabels))
    return {"ok": True}


class MoveIn(BaseModel):
    folder: str
    uids: List[int]
    to: Optional[str] = None      # a folder name ...
    role: Optional[str] = None    # ... or a role: archive | junk | inbox


@app.post(API + "/a/{acct}/move")
def post_move(body: MoveIn, sa=Depends(account)):
    s, acct = sa
    if not body.uids:
        return {"ok": True}

    def run():
        dest = body.to
        if not dest:
            owner = imap.shared_owner(body.folder)
            if body.role == "inbox":
                dest = (imap.SHARED + owner) if owner else "INBOX"
            elif body.role in ("archive", "junk"):
                dest = imap.role_folder(c, body.role, create=True, owner=owner)
            else:
                raise HTTPException(400, "Where to?")
        imap.move(c, body.folder, body.uids, dest)
        return {"ok": True, "to": dest}

    with imap.use(s, acct) as c:
        return mail_errors(run)


class FolderIn(BaseModel):
    folder: str


@app.get(API + "/a/{acct}/folder-icons")
def folder_icons(sa=Depends(account)):
    """{folder: domain} for the user's own folders (the organisation that usually mails into each)."""
    s, acct = sa
    with imap.use(s, acct) as c:
        return {"icons": mail_errors(lambda: icons.folder_domains(c, acct))}


@app.get(API + "/icon")
def folder_icon(d: str, s=Depends(session)):
    d = d.strip().lower()
    if not icons.DOMAIN_RE.match(d) or not icons.allowed(s.accounts, d):
        raise HTTPException(404, "No icon")
    res = icons.icon(d)
    if not res:
        return Response(status_code=404, headers={"Cache-Control": "no-store"})   # don't let a miss stick in the browser
    return Response(res[0], media_type=res[1], headers={"Cache-Control": "private, max-age=604800",
                    "X-Content-Type-Options": "nosniff", "Content-Security-Policy": "default-src 'none'; sandbox"})


@app.post(API + "/a/{acct}/empty")
def empty_folder(body: FolderIn, sa=Depends(account)):
    """Permanently delete everything in Trash or Junk (only those two)."""
    s, acct = sa

    def run():
        owner = imap.shared_owner(body.folder)
        if body.folder not in (imap.role_folder(c, "trash", owner=owner), imap.role_folder(c, "junk", owner=owner)):
            raise HTTPException(400, "Only Trash and Junk can be emptied")
        c.select_folder(body.folder)
        uids = c.search(["ALL"])
        if uids:
            c.add_flags(uids, [b"\\Deleted"])
            c.uid_expunge(uids)
        return {"ok": True, "count": len(uids)}
    with imap.use(s, acct) as c:
        return mail_errors(run)


@app.post(API + "/a/{acct}/markread")
def mark_all_read(body: FolderIn, sa=Depends(account)):
    s, acct = sa

    def run():
        c.select_folder(body.folder)
        uids = c.search(["UNSEEN"])
        if uids:
            c.add_flags(uids, [b"\\Seen"])
        return {"ok": True, "count": len(uids)}
    with imap.use(s, acct) as c:
        return mail_errors(run)


class DeleteIn(BaseModel):
    folder: str
    uids: List[int]


@app.post(API + "/a/{acct}/delete")
def post_delete(body: DeleteIn, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        return {"ok": True, "result": mail_errors(lambda: imap.delete(c, body.folder, body.uids))}


@app.get(API + "/health")
def health():
    return {"ok": True, "version": __version__}


# ── writing mail ────────────────────────────────────────────────────

def compose_errors(fn):
    try:
        return mail_errors(fn)
    except compose.ComposeError as e:
        raise HTTPException(e.status, str(e))


@app.post(API + "/a/{acct}/upload")
async def upload(request: Request, sa=Depends(account)):
    s, _acct = sa
    length = int(request.headers.get("content-length") or 0)
    if length > compose.MAX_FILE:
        raise HTTPException(413, "Files can be up to 25 MB")
    data = await request.body()
    name = urllib.parse.unquote(request.headers.get("x-file-name") or "attachment").replace("/", "_").replace("\\", "_")
    ctype = (request.headers.get("content-type") or "application/octet-stream").split(";")[0].strip()[:100]
    try:
        return await run_in_threadpool(compose.save_upload, s.id, name, ctype, data)
    except compose.ComposeError as e:
        raise HTTPException(e.status, str(e))


@app.get(API + "/a/{acct}/quote")
def quote(folder: str, uid: int, images: int = 0, sa=Depends(account)):
    """Everything the compose window needs to reply to / forward a message."""
    s, acct = sa

    def run():
        with imap.use(s, acct) as c:
            raw, _ = imap._raw(c, folder, uid)
            msg, sm = imap.parsed(raw, acct)
            return {
                "smime": {"encrypted": bool(sm and sm.get("encrypted"))},
                "html": mime.quote_html(msg, bool(images), _cid_url(acct, folder, uid)),
                "messageId": str(msg.get("Message-ID") or "").strip(), "references": str(msg.get("References") or ""),
                "subject": mime.dh(str(msg.get("Subject") or "")), "date": str(msg.get("Date") or ""),
                "from": mime.addresses(msg, "From"), "to": mime.addresses(msg, "To"), "cc": mime.addresses(msg, "Cc"),
                "replyTo": mime.addresses(msg, "Reply-To"),
                "attachments": [{"ref": {"acct": acct, "folder": folder, "uid": uid, "part": a["part"]}, "name": a["name"], "size": a["size"], "type": a["type"]}
                                for a in mime.attachments(msg) if not a["inline"]],
            }
    return mail_errors(run)


def _remember_recipients(s, body):
    st = auth.get_settings(s.primary)
    recent = st.get("recent") or []
    seen = {r.get("email") for r in recent}
    for a in (body.get("to") or []) + (body.get("cc") or []) + (body.get("bcc") or []):
        em = (a.get("email") or "").strip().lower()
        if em and em not in seen:
            recent.insert(0, {"email": em, "name": (a.get("name") or "")[:120]})
            seen.add(em)
    st["recent"] = recent[:300]
    auth.put_settings(s.primary, st)


def _smime_check(body, send_as):
    """S-05b: refuse what cannot be signed / encrypted before anything is built."""
    if not (body.get("sign") or body.get("encrypt")):
        return
    if send_as:
        raise HTTPException(400, "Signing and encryption use your own certificate: send from your own address, or turn them off.")
    if body.get("secure") and body.get("encrypt"):
        raise HTTPException(400, "Choose one: send securely through the portal, or encrypt with certificates.")


def _smime_protect(acct, msg, rcpts, body):
    if not (body.get("sign") or body.get("encrypt")):
        return msg
    try:
        return smime.protect(acct, msg, rcpts, bool(body.get("sign")), bool(body.get("encrypt")))
    except smime.SmimeError as e:
        raise compose.ComposeError(400, str(e))


@app.post(API + "/a/{acct}/send")
def send(body: dict, request: Request, sa=Depends(account)):
    s, acct = sa
    body.pop("draft", None)
    if body.get("secure") and not secure.available():   # S-05a: never send in plain text what was meant to go securely
        raise HTTPException(400, "Sending securely is not switched on for this server. Turn it off to send normally.")
    send_as = (body.pop("sendAs", None) or "").strip().lower() or None
    if send_as == acct:
        send_as = None
    _smime_check(body, send_as)

    def run():
        name = check_send_as(acct, send_as) if send_as else sender_name(s, acct)
        with imap.use(s, acct) as c:
            msg, rcpts = compose.build(s, acct, name, body, c, from_addr=send_as)
        msg = _smime_protect(acct, msg, rcpts, body)
        refused = compose.smtp_send(acct, s.password(acct), msg, rcpts, env_from=send_as)
        with imap.use(s, acct) as c:
            compose.append(c, "sent", msg, [b"\\Seen"], owner=send_as)   # sent as a shared mailbox: its own Sent
            compose.mark_original(c, body.get("replyOf"), body.get("mode"))
            compose.discard_draft(c, body.get("draftUid"))
        auth.log("sent", acct, client_ip(request), "rcpts=%d%s" % (len(rcpts), (" as=" + send_as) if send_as else ""))
        try:
            _remember_recipients(s, body)
        except Exception:
            pass
        return {"ok": True, "refused": refused}
    return compose_errors(run)


@app.post(API + "/a/{acct}/draft")
def save_draft(body: dict, sa=Depends(account)):
    s, acct = sa
    body["draft"] = True

    def run():
        with imap.use(s, acct) as c:
            msg, _ = compose.build(s, acct, sender_name(s, acct), body, c)
            folder, uid = compose.append(c, "drafts", msg, [b"\\Seen", b"\\Draft"])
            if body.get("draftUid") and body.get("draftUid") != uid:
                compose.discard_draft(c, body.get("draftUid"))
        atts = [{"ref": {"acct": acct, "folder": folder, "uid": uid, "part": a["part"]}, "name": a["name"], "size": a["size"], "type": a["type"]}
                for a in mime.attachments(msg) if not a["inline"] and not (a["cid"] and a["cid"].lower() in mime.referenced_cids(msg))] if uid else None
        return {"draftUid": uid, "folder": folder, "attachments": atts}
    return compose_errors(run)


@app.get(API + "/a/{acct}/draft")
def open_draft(folder: str, uid: int, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        return compose_errors(lambda: compose.load_draft(c, folder, uid, acct, _cid_url(acct, folder, uid)))


class DiscardIn(BaseModel):
    draftUid: Optional[int] = None


@app.post(API + "/a/{acct}/discard")
def discard(body: DiscardIn, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        mail_errors(lambda: compose.discard_draft(c, body.draftUid))
    return {"ok": True}


# ── mailing-list links (I-04): no sign-in, a signed token per member ──

def _list_page(res):
    code, body = res
    return HTMLResponse(body, status_code=code, headers={"Cache-Control": "no-store", "Referrer-Policy": "no-referrer",
                                                        "Content-Security-Policy": "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'"})


# ── secure-message portal (S-05a): outside recipients read a "send securely" message here (no GenCore account) ──
def _sec_page(res):
    code, body = res
    return HTMLResponse(body, status_code=code, headers={"Cache-Control": "no-store", "Referrer-Policy": "no-referrer",
                                                        "X-Robots-Tag": "noindex", "Content-Security-Policy": secure.CSP})


async def _sec_form(request):
    raw = await request.body()
    f = {k: v[0] for k, v in urllib.parse.parse_qs(raw[:200000].decode("utf-8", "replace")).items()}
    try:
        i = int(f.get("i") or 0)
    except ValueError:
        i = 0
    return i, (f.get("k") or "")[:64], f


def _sec_cookie(request, i):
    return request.cookies.get("%s%d" % (secure.COOKIE, i))


@app.get(API + "/secure/v")
def secure_view(request: Request, i: int = 0, k: str = ""):
    return _sec_page(secure.view(i, k[:64], _sec_cookie(request, i)))


@app.post(API + "/secure/code")
async def secure_code(request: Request):
    i, k, _f = await _sec_form(request)
    return _sec_page(await run_in_threadpool(secure.send_code, i, k))


@app.post(API + "/secure/verify")
async def secure_verify(request: Request):
    i, k, f = await _sec_form(request)
    code, body, token = await run_in_threadpool(secure.verify, i, k, f.get("code", "")[:12])
    if not token:
        return _sec_page((code, body))
    r = RedirectResponse("%s/secure/v?%s" % (API, urllib.parse.urlencode({"i": i, "k": k})), status_code=303)
    r.set_cookie("%s%d" % (secure.COOKIE, i), token, max_age=secure.PASS_LIFE, httponly=True, secure=True, samesite="lax",
                 path=API + "/secure/")
    return r


@app.post(API + "/secure/reply")
async def secure_reply(request: Request):
    i, k, f = await _sec_form(request)
    return _sec_page(await run_in_threadpool(secure.reply, i, k, _sec_cookie(request, i), f.get("text", "")))


@app.get(API + "/secure/a")
def secure_attachment(request: Request, i: int = 0, k: str = "", p: int = -1, cid: str = ""):
    code, data, ctype, name = secure.attachment(i, k[:64], _sec_cookie(request, i), p, cid[:200])
    if code != 200:
        return Response("Not found", status_code=404, media_type="text/plain")
    inline = bool(cid) and ctype.startswith("image/") and ctype != "image/svg+xml"
    disp = "%s; filename*=UTF-8''%s" % ("inline" if inline else "attachment", urllib.parse.quote(name.replace("\r", "").replace("\n", "")))
    return Response(data, media_type=ctype if inline else "application/octet-stream",
                    headers={"Content-Disposition": disp, "X-Content-Type-Options": "nosniff", "Cache-Control": "no-store",
                             "Content-Security-Policy": "default-src 'none'; sandbox"})


@app.get(API + "/lists/u")
def list_unsub_page(m: int = 0, t: str = ""):
    return _list_page(lists.unsubscribe(m, t[:64], False))


@app.post(API + "/lists/u")
def list_unsub(m: int = 0, t: str = ""):
    return _list_page(lists.unsubscribe(m, t[:64], True))


@app.get(API + "/lists/confirm")
def list_confirm_page(m: int = 0, t: str = ""):
    return _list_page(lists.confirm(m, t[:64], False))


@app.post(API + "/lists/confirm")
def list_confirm(m: int = 0, t: str = ""):
    return _list_page(lists.confirm(m, t[:64], True))


# ── live updates ────────────────────────────────────────────────────

@app.get(API + "/events")
async def live(request: Request, s=Depends(session)):
    q: asyncio.Queue = asyncio.Queue(maxsize=200)
    loop = asyncio.get_running_loop()

    def push(ev):
        loop.call_soon_threadsafe(lambda: q.full() or q.put_nowait(ev))

    subs = [events.subscribe(s, a, push) for a in s.accounts]

    async def gen():
        checked = time.time()
        try:
            yield "retry: 5000\n\n"
            while True:
                if await request.is_disconnected():
                    break
                # sign-out, a password change or a removed account may have been handled by another worker
                if time.time() - checked >= 60:
                    checked = time.time()
                    now = await asyncio.to_thread(auth.accounts_now, s.id)
                    if now is None or now != set(s.accounts):
                        break            # the app reconnects (retry) with the current sign-in, or not at all
                try:
                    ev = await asyncio.wait_for(q.get(), 20)
                    yield "data: %s\n\n" % json.dumps(ev)
                except asyncio.TimeoutError:
                    yield ": ping\n\n"
        finally:
            for sub in subs:
                sub.close()

    return StreamingResponse(gen(), media_type="text/event-stream",
                             headers={"Cache-Control": "no-store", "X-Accel-Buffering": "no"})


# ── rules, automatic replies, blocked senders (Sieve) ───────────────

@app.get(API + "/a/{acct}/sieve")
def get_sieve(sa=Depends(account)):
    s, acct = sa
    try:
        return sieve.load(acct, s.password(acct))
    except (sieve.SieveError, OSError) as e:
        raise HTTPException(502, "Could not read the rules: %s" % str(e)[:200])


@app.put(API + "/a/{acct}/sieve")
def put_sieve(body: dict, request: Request, sa=Depends(account)):
    s, acct = sa
    with imap.use(s, acct) as c:
        names = mail_errors(lambda: [f["name"] for f in imap.folders(c)])
    try:
        res = sieve.save(acct, s.password(acct), body, names)
    except sieve.SieveError as e:
        raise HTTPException(400, str(e))
    except OSError as e:
        raise HTTPException(502, "Could not save the rules: %s" % str(e)[:200])
    fwd = sorted({em for r in res["rules"] if r.get("on") for em in r["actions"].get("forwardTo", [])})
    auth.log("rules-saved", acct, client_ip(request),
             "rules=%d autoreply=%s blocked=%d forward=%s" % (len(res["rules"]), res["autoreply"].get("on"), len(res["blocked"]), ",".join(fwd) or "-"))
    return res


@app.post(API + "/a/{acct}/sieve/apply")
def apply_rule(body: dict, request: Request, sa=Depends(account)):
    """Run one saved rule on the mail already in the Inbox (newest 2000). Forwarding is never done for old mail."""
    s, acct = sa
    rid = str(body.get("id") or "")
    try:
        rules = sieve.load(acct, s.password(acct)).get("rules") or []
    except (sieve.SieveError, OSError) as e:
        raise HTTPException(502, "Could not read the rules: %s" % str(e)[:200])
    rule = next((r for r in rules if r.get("id") == rid), None)
    if not rule:
        raise HTTPException(404, "Save the rule first")
    with imap.use(s, acct) as c:
        n = mail_errors(lambda: imap.apply_rule(c, rule))
    auth.log("rule-applied", acct, client_ip(request), "rule=%s messages=%d" % (rule.get("name", "")[:60], n))
    return {"ok": True, "count": n}


# ── send later ──────────────────────────────────────────────────────

@app.post(API + "/a/{acct}/schedule")
def schedule_send(body: dict, request: Request, sa=Depends(account)):
    s, acct = sa
    try:
        send_at = int(body.get("sendAt") or 0)
    except (TypeError, ValueError):
        send_at = 0
    now = int(time.time())
    if send_at < now + 30 or send_at > now + 366 * 86400:
        raise HTTPException(400, "Pick a time in the future (up to a year ahead)")
    body.pop("draft", None)
    if body.get("secure") and not secure.available():
        raise HTTPException(400, "Sending securely is not switched on for this server. Turn it off to send normally.")
    if body.get("sendAs"):
        raise HTTPException(400, "Send later isn't available when sending as a shared mailbox yet. Send it now, or send later from your own address.")

    _smime_check(body, None)

    def run():
        with imap.use(s, acct) as c:
            msg, rcpts = compose.build(s, acct, sender_name(s, acct), body, c)
            msg = _smime_protect(acct, msg, rcpts, body)
            compose.mark_original(c, body.get("replyOf"), body.get("mode"))
            compose.discard_draft(c, body.get("draftUid"))
        to = ", ".join((a.get("name") or a.get("email") or "") for a in (body.get("to") or []))
        sid = scheduled.schedule(s.primary, acct, msg, rcpts, send_at, {"subject": str(msg.get("Subject") or ""), "to": to})
        auth.log("scheduled", acct, client_ip(request), "id=%d at=%d rcpts=%d" % (sid, send_at, len(rcpts)))
        return {"ok": True, "id": sid, "sendAt": send_at}
    return compose_errors(run)


@app.get(API + "/scheduled")
def list_scheduled(s=Depends(session)):
    return {"items": scheduled.rows_for(s.accounts)}


@app.post(API + "/scheduled/{sid}/cancel")
def cancel_scheduled(sid: int, s=Depends(session)):
    acct, raw = scheduled.cancel(sid, s.accounts)
    if not acct:
        raise HTTPException(404, "Already sent or cancelled")
    uid = None
    if raw:
        with imap.use(s, acct) as c:
            def put_back():
                folder = imap.role_folder(c, "drafts", create=True)
                res = c.append(folder, raw, flags=[b"\\Seen", b"\\Draft"], msg_time=None)
                m = re.search(rb"APPENDUID \d+ (\d+)", res or b"")
                return int(m.group(1)) if m else None
            uid = mail_errors(put_back)
    return {"ok": True, "acct": acct, "draftUid": uid}


@app.post(API + "/scheduled/{sid}/send-now")
def send_scheduled_now(sid: int, s=Depends(session)):
    if not scheduled.send_now(sid, s.accounts):
        raise HTTPException(404, "Already sent or cancelled")
    return {"ok": True}


# ── contacts and the company directory ──────────────────────────────

class ContactIn(BaseModel):
    name: str = ""
    email: str = ""
    company: str = ""
    title: str = ""
    phone: str = ""
    notes: str = ""


def _contact_ok(c: ContactIn):
    if not (c.name.strip() or c.email.strip()):
        raise HTTPException(400, "Enter a name or an email address")
    if c.email.strip() and not compose.EMAIL_RE.match(c.email.strip()):
        raise HTTPException(400, "Not a valid email address")
    return {"name": c.name.strip()[:200], "email": c.email.strip().lower()[:255], "company": c.company.strip()[:200],
            "title": c.title.strip()[:200], "phone": c.phone.strip()[:60], "notes": c.notes[:5000]}


def dav_errors(fn):
    try:
        return fn()
    except dav.DavError as e:
        raise HTTPException(e.status, str(e))
    except calendars.CalError as e:
        raise HTTPException(400, str(e))


@app.get(API + "/contacts")
def get_contacts(s=Depends(session)):
    return dav_errors(lambda: {"items": contacts.list_all(s.primary, s.password(s.primary))})


@app.post(API + "/contacts")
def add_contact(body: ContactIn, s=Depends(session)):
    c = _contact_ok(body)
    return dav_errors(lambda: {"id": contacts.create(s.primary, s.password(s.primary), c)})


@app.put(API + "/contacts/{cid}")
def update_contact(cid: str, body: ContactIn, s=Depends(session)):
    c = _contact_ok(body)
    dav_errors(lambda: contacts.update(s.primary, s.password(s.primary), cid, c))
    return {"ok": True}


@app.delete(API + "/contacts/{cid}")
def delete_contact(cid: str, s=Depends(session)):
    dav_errors(lambda: contacts.remove(s.primary, s.password(s.primary), cid))
    return {"ok": True}


# ── calendar ────────────────────────────────────────────────────────

ACCT_COLORS = ["#1f62d6", "#2c7a5b", "#6b4fa3", "#a4542a", "#9b2c5b", "#1f6f8b"]


def _parse_range(start, end):
    try:
        a = calendars.dt.datetime.fromisoformat(start.replace("Z", "+00:00")).astimezone(calendars.UTC)
        b = calendars.dt.datetime.fromisoformat(end.replace("Z", "+00:00")).astimezone(calendars.UTC)
    except ValueError:
        raise HTTPException(400, "Bad date range")
    if not (a < b) or (b - a).days > 62:
        raise HTTPException(400, "Ask for at most two months at a time")
    return a, b


@app.get(API + "/calendar/events")
def calendar_events(start: str, end: str, s=Depends(session)):
    a, b = _parse_range(start, end)
    cals, events, errors = [], [], []
    for i, acct in enumerate(s.accounts):
        pw = s.password(acct)
        try:
            for col in dav.collections(acct, pw):
                if col["kind"] != "calendar":
                    continue
                color = col["color"] or ACCT_COLORS[i % len(ACCT_COLORS)]
                cals.append({"acct": acct, "name": col["name"], "displayname": col["displayname"], "color": color})
                for href, etag, ics in dav.calendar_query(acct, pw, col["name"], a, b):
                    try:
                        for occ in calendars.expand(ics, a, b):
                            ev = calendars.event_json(occ, acct, col["name"], color, href, etag, occurrence=True)
                            ev["recurring"] = bool(occ.get("rrule")) or "RRULE" in ics
                            events.append(ev)
                    except Exception:
                        continue
        except dav.DavError as e:
            errors.append("%s: %s" % (acct, e))
    return {"calendars": cals, "events": events, "errors": errors}


def _own_href(acct, coll, href):
    # Radicale returns hrefs percent-encoded ("demo%40example.org"): compare decoded forms. A decoded "/" or ".." after
    # the collection (an encoded %2F, say) still fails the check.
    base = urllib.parse.unquote(dav.coll_path(acct, coll))
    plain = urllib.parse.unquote(href or "")
    if not href or not plain.startswith(base) or "/" in plain[len(base):] or ".." in plain:
        raise HTTPException(400, "That event is not in your calendar")
    return href


def _send_itip(s, acct, to_list, cal, method, subject, text):
    if not to_list:
        return
    msg = calendars.itip_message(acct, sender_name(s, acct), to_list, cal, method, subject, text)
    compose.smtp_send(acct, s.password(acct), msg, [a["email"] for a in to_list])


class EventIn(BaseModel):
    acct: str
    calendar: str = "calendar"
    href: Optional[str] = None       # set when editing
    etag: Optional[str] = None
    event: dict
    notify: bool = True              # send invitations / updates / cancellations to attendees


@app.post(API + "/calendar/event")
def save_event(body: EventIn, request: Request, s=Depends(session)):
    acct = body.acct.lower()
    if acct not in s.accounts:
        raise HTTPException(403, "This account is not added in this app")
    pw = s.password(acct)

    def run():
        d = body.event
        uid, seq, old_atts = None, 0, {}
        if body.href:
            path = _own_href(acct, body.calendar, body.href)
            text, etag = dav.get(acct, pw, path)
            if text is None:
                raise dav.DavError(404, "The event no longer exists")
            _, old = calendars.master(text)
            old_json = calendars.event_json(old, acct, body.calendar, None)
            uid, seq = old_json["uid"], old_json["sequence"] + 1
            old_atts = {a["email"].lower(): a["status"] for a in old_json["attendees"]}
            if old_json["organizer"] and old_json["organizer"]["email"].lower() != acct:
                raise dav.DavError(403, "Only the organiser can change this meeting; you can respond to it from the invitation.")
            if d.get("keepTimes") and old_json["repeat"] != "none":
                d["start"], d["end"], d["allDay"] = old_json["start"], old_json["end"], old_json["allDay"]
        for a in d.get("attendees") or []:
            if not compose.EMAIL_RE.match(a.get("email") or ""):
                raise calendars.CalError("Not a valid attendee address: %s" % a.get("email"))
            a["status"] = old_atts.get(a["email"].lower(), "NEEDS-ACTION")
        ev = calendars.make_vevent(d, acct, sender_name(s, acct), uid=uid, sequence=seq)
        uid = str(ev.get("uid"))
        path = body.href or dav.item_path(acct, body.calendar, uid, ".ics")
        dav.put(acct, pw, path, calendars.wrap(ev).to_ical().decode(), "text/calendar",
                etag=body.etag if body.href else None, create_only=not body.href)
        atts = d.get("attendees") or []
        if body.notify and atts:
            title = str(ev.get("summary"))
            _send_itip(s, acct, atts, calendars.wrap(ev, "REQUEST"), "REQUEST",
                       ("Updated invitation: " if body.href else "Invitation: ") + title,
                       calendars.invite_text(ev, "%s invites you to: %s" % (sender_name(s, acct) or acct, title)))
            auth.log("invite-sent", acct, client_ip(request), "uid=%s attendees=%d" % (uid, len(atts)))
        return {"ok": True, "uid": uid}

    try:
        return dav_errors(run)
    except compose.ComposeError as e:
        raise HTTPException(e.status, "Saved, but the invitations were not sent: %s" % e)


class EventDelIn(BaseModel):
    acct: str
    calendar: str = "calendar"
    href: str
    notify: bool = True


@app.post(API + "/calendar/delete")
def delete_event(body: EventDelIn, s=Depends(session)):
    acct = body.acct.lower()
    if acct not in s.accounts:
        raise HTTPException(403, "This account is not added in this app")
    pw = s.password(acct)

    def run():
        path = _own_href(acct, body.calendar, body.href)
        text, _ = dav.get(acct, pw, path)
        if text is not None and body.notify:
            _, ev = calendars.master(text)
            if ev is not None:
                info = calendars.event_json(ev, acct, body.calendar, None)
                if info["organizer"] and info["organizer"]["email"].lower() == acct and info["attendees"]:
                    ev["sequence"] = info["sequence"] + 1
                    ev["status"] = "CANCELLED"
                    try:
                        _send_itip(s, acct, info["attendees"], calendars.wrap(ev, "CANCEL"), "CANCEL",
                                   "Cancelled: " + info["title"], calendars.invite_text(ev, "This meeting has been cancelled: " + info["title"]))
                    except compose.ComposeError:
                        pass
        dav.delete(acct, pw, path)
        return {"ok": True}
    return dav_errors(run)


class InviteIn(BaseModel):
    folder: str
    uid: int
    response: str      # ACCEPTED | TENTATIVE | DECLINED (to a REQUEST), REMOVE (a CANCEL), APPLY (a REPLY, organiser side)


@app.post(API + "/a/{acct}/invite")
def respond_invite(body: InviteIn, request: Request, sa=Depends(account)):
    s, acct = sa
    pw = s.password(acct)
    resp = body.response.upper()
    if resp not in ("ACCEPTED", "TENTATIVE", "DECLINED", "REMOVE", "APPLY"):
        raise HTTPException(400, "Unknown response")

    def run():
        with imap.use(s, acct) as c:
            raw, _ = imap._raw(c, body.folder, body.uid)
        msg = mime.parse(raw)
        part = next((p for p in msg.walk() if p.get_content_type() in ("text/calendar", "application/ics")), None)
        if part is None:
            raise calendars.CalError("This message has no invitation")
        cal = calendars.Calendar.from_ical(part.get_payload(decode=True) or b"")
        method = str(cal.get("method") or "REQUEST").upper()
        ev = next((x for x in cal.walk("VEVENT")), None)
        if ev is None:
            raise calendars.CalError("This message has no event")
        uid = str(ev.get("uid"))
        path = dav.item_path(acct, "calendar", uid, ".ics")
        if resp in ("ACCEPTED", "TENTATIVE", "DECLINED"):
            if method != "REQUEST":
                raise calendars.CalError("This is not an invitation")
            calendars.set_partstat(ev, acct, resp)
            for k in ("method",):
                cal.pop(k, None)
            if resp == "DECLINED":
                dav.delete(acct, pw, path)
            else:
                existing, etag = dav.get(acct, pw, path)
                dav.put(acct, pw, path, calendars.wrap(ev).to_ical().decode(), "text/calendar", etag=etag)
            org = ev.get("organizer")
            if org:
                rep = calendars.wrap(calendars.reply_vevent(ev, acct, sender_name(s, acct), resp), "REPLY")
                word = calendars.STATUS_WORD[resp]
                _send_itip(s, acct, [{"email": calendars._addr(org), "name": calendars._cn(org)}], rep, "REPLY",
                           "%s: %s" % (word, ev.get("summary")), "%s has %s this meeting." % (sender_name(s, acct) or acct, word.lower()))
            with imap.use(s, acct) as c:
                c.select_folder(body.folder)
                c.add_flags([body.uid], [b"\\Answered"])
            auth.log("invite-" + resp.lower(), acct, client_ip(request), "uid=%s" % uid)
            return {"ok": True, "status": resp}
        if resp == "REMOVE":
            dav.delete(acct, pw, path)
            return {"ok": True}
        # APPLY: an attendee's reply to a meeting I organised -> record their answer in my copy
        text, etag = dav.get(acct, pw, path)
        if text is None:
            raise calendars.CalError("The meeting is not in your calendar any more")
        mycal, mine = calendars.master(text)
        for a in (ev.get("attendee") if isinstance(ev.get("attendee"), list) else [ev.get("attendee")]):
            if a is not None:
                calendars.set_partstat(mine, calendars._addr(a), str(a.params.get("PARTSTAT", "NEEDS-ACTION")))
        dav.put(acct, pw, path, mycal.to_ical().decode(), "text/calendar", etag=etag)
        return {"ok": True}

    try:
        return dav_errors(run)
    except compose.ComposeError as e:
        raise HTTPException(e.status, "Your calendar was updated, but the reply to the organiser was not sent: %s" % e)


_dir_cache = {"t": 0, "items": []}


@app.get(API + "/directory")
def directory(s=Depends(session)):
    """Everyone with an active mailbox on our domains (name + address only)."""
    if time.time() - _dir_cache["t"] > 300:
        rows = db.q("SELECT username, name FROM vmail.mailbox WHERE active=1 ORDER BY name, username")
        _dir_cache["items"] = [{"email": r["username"], "name": r["name"] or ""} for r in rows
                               if r["username"].rsplit("@", 1)[-1] in config.DOMAINS]
        _dir_cache["t"] = time.time()
    return {"items": _dir_cache["items"]}


def _housekeeping():
    while True:
        try:
            auth.purge_expired()
            compose.purge_uploads()
        except Exception:
            pass
        time.sleep(3600)


threading.Thread(target=_housekeeping, daemon=True, name="housekeeping").start()
scheduled.start()
