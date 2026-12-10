# SPDX-License-Identifier: GPL-3.0-or-later
"""Single sign-on with OpenID Connect (roadmap I-02): Microsoft Entra ID, Google Workspace, Keycloak or any provider
with discovery. Authorization code flow with PKCE, a nonce and a state tied to the browser by a cookie.

The ID token comes straight from the provider's token endpoint over a verified TLS connection, authenticated with the
client secret, so (OpenID Connect Core 3.1.3.7) its issuer is checked through TLS; the claims are checked here:
issuer, audience, expiry, nonce, and a verified email address. Settings come from the panel (view
emailpanel.sso_settings, keys oidc_*).
"""
import base64
import hashlib
import json
import secrets
import ssl
import time
import urllib.error
import urllib.parse
import urllib.request

from . import db

STATE_LIFE = 600
_disc = {}   # issuer -> (fetched, metadata)


class SSOError(Exception):
    """A message the person can read; shown on the sign-in page."""


def _b64url(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def _h(v):
    return hashlib.sha256(v.encode()).hexdigest()


def settings():
    try:
        return {r["k"]: r["v"] or "" for r in db.q("SELECT k, v FROM emailpanel.sso_settings")}
    except Exception:  # noqa: BLE001 - migration 0020 not applied: SSO is off
        return {}


def enabled(s=None):
    s = settings() if s is None else s
    return s.get("oidc_on") == "1" and bool(s.get("oidc_issuer")) and bool(s.get("oidc_client_id"))


def label(s):
    return (s.get("oidc_label") or "").strip() or "Sign in with your organisation"


def _fetch(url, data=None, allow_http=False):
    if not (url.startswith("https://") or (allow_http and url.startswith("http://"))):
        raise SSOError("The identity provider must use https")
    req = urllib.request.Request(url, data=urllib.parse.urlencode(data).encode() if data else None,
                                 headers={"Accept": "application/json", "User-Agent": "GenCore-SSO"})
    try:
        with urllib.request.urlopen(req, timeout=15, context=ssl.create_default_context()) as r:
            body = r.read(1024 * 1024)
    except urllib.error.HTTPError as e:
        detail = ""
        try:
            j = json.loads(e.read(65536) or b"{}")
            detail = j.get("error_description") or j.get("error") or ""
        except ValueError:
            pass
        raise SSOError("The identity provider refused the sign-in%s" % (": " + str(detail)[:200] if detail else "")) from e
    except (urllib.error.URLError, OSError) as e:
        raise SSOError("The identity provider cannot be reached") from e
    try:
        return json.loads(body)
    except ValueError as e:
        raise SSOError("The identity provider sent an answer that is not JSON") from e


def discovery(s):
    issuer = s["oidc_issuer"].strip().rstrip("/")
    hit = _disc.get(issuer)
    if hit and time.time() - hit[0] < 3600:
        return hit[1]
    meta = _fetch(issuer + "/.well-known/openid-configuration", allow_http=s.get("oidc_allow_http") == "1")
    if str(meta.get("issuer", "")).rstrip("/") != issuer:
        raise SSOError("The identity provider's discovery document names another issuer")
    for k in ("authorization_endpoint", "token_endpoint"):
        if not isinstance(meta.get(k), str):
            raise SSOError("The identity provider's discovery document has no %s" % k)
    _disc[issuer] = (time.time(), meta)
    return meta


def start(redirect_uri, next_path):
    """Returns (provider URL to send the browser to, browser cookie value)."""
    s = settings()
    if not enabled(s):
        raise SSOError("Single sign-on is not switched on")
    meta = discovery(s)
    state, nonce, verifier, browser = (secrets.token_urlsafe(32) for _ in range(4))
    now = int(time.time())
    db.run("DELETE FROM sso_states WHERE created < %s", (now - STATE_LIFE,))
    db.run("INSERT INTO sso_states (state_hash, browser_hash, nonce, verifier, next, created) VALUES (%s,%s,%s,%s,%s,%s)",
           (_h(state), _h(browser), nonce, verifier, next_path[:255], now))
    q = {"response_type": "code", "client_id": s["oidc_client_id"], "redirect_uri": redirect_uri,
         "scope": "openid email profile", "state": state, "nonce": nonce, "prompt": "select_account",
         "code_challenge": _b64url(hashlib.sha256(verifier.encode()).digest()), "code_challenge_method": "S256"}
    if s.get("oidc_domain_hint"):
        q["domain_hint" if "microsoftonline" in s["oidc_issuer"] else "hd"] = s["oidc_domain_hint"]
    sep = "&" if "?" in meta["authorization_endpoint"] else "?"
    return meta["authorization_endpoint"] + sep + urllib.parse.urlencode(q), browser


def _claims(id_token):
    try:
        part = id_token.split(".")[1]
        return json.loads(base64.urlsafe_b64decode(part + "=" * (-len(part) % 4)))
    except (IndexError, ValueError) as e:
        raise SSOError("The identity provider sent an unreadable ID token") from e


def finish(redirect_uri, code, state, browser):
    """Checks the answer from the provider; returns (mailbox address, next path)."""
    s = settings()
    if not enabled(s):
        raise SSOError("Single sign-on is not switched on")
    if not code or not state:
        raise SSOError("The identity provider did not sign you in")
    row = db.one("SELECT * FROM sso_states WHERE state_hash = %s", (_h(state),))
    if row:
        db.run("DELETE FROM sso_states WHERE state_hash = %s", (row["state_hash"],))
    if not row or int(time.time()) - row["created"] > STATE_LIFE:
        raise SSOError("The sign-in took too long or was started elsewhere. Try again.")
    if not browser or not secrets.compare_digest(_h(browser), row["browser_hash"]):
        raise SSOError("The sign-in was started in another browser. Try again.")
    meta = discovery(s)
    tok = _fetch(meta["token_endpoint"], {"grant_type": "authorization_code", "code": code, "redirect_uri": redirect_uri,
                                          "client_id": s["oidc_client_id"], "client_secret": s.get("oidc_client_secret", ""),
                                          "code_verifier": row["verifier"]}, allow_http=s.get("oidc_allow_http") == "1")
    if not isinstance(tok.get("id_token"), str):
        raise SSOError("The identity provider sent no ID token")
    c = _claims(tok["id_token"])
    now = time.time()
    aud = c.get("aud")
    auds = aud if isinstance(aud, list) else [aud]
    if str(c.get("iss", "")).rstrip("/") != str(meta["issuer"]).rstrip("/"):
        raise SSOError("The ID token comes from another issuer")
    if s["oidc_client_id"] not in auds or (len(auds) > 1 and c.get("azp") != s["oidc_client_id"]):
        raise SSOError("The ID token is for another application")
    if not isinstance(c.get("exp"), (int, float)) or c["exp"] < now - 60:
        raise SSOError("The ID token has expired")
    if not secrets.compare_digest(str(c.get("nonce", "")), row["nonce"]):
        raise SSOError("The ID token does not belong to this sign-in")
    claim = s.get("oidc_claim") or "email"
    addr = c.get(claim)
    if not isinstance(addr, str) or "@" not in addr:
        raise SSOError("Your account at the identity provider has no email address (%s)" % claim)
    if claim == "email" and c.get("email_verified") is False:
        raise SSOError("Your email address is not verified at the identity provider")
    return addr.strip().lower(), row["next"]
