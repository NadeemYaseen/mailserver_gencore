#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""A tiny OpenID Connect provider for the smoke test of single sign-on (I-02). Test use only: plain HTTP, no real
sign-in page. /authorize signs in whoever the test names with ?mock_user= and redirects back with a code; /token
checks the client secret and the PKCE verifier and returns an ID token (unsigned; GenCore checks the claims of a
token it fetched itself, as OpenID Connect allows).
Env: MOCK_ISSUER (default http://idp:8080), MOCK_CLIENT_ID, MOCK_CLIENT_SECRET.
"""
import base64
import hashlib
import json
import os
import secrets
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ISSUER = os.environ.get("MOCK_ISSUER", "http://idp:8080")
CLIENT_ID = os.environ.get("MOCK_CLIENT_ID", "smoke-client")
SECRET = os.environ.get("MOCK_CLIENT_SECRET", "smoke-secret")
CODES = {}


def b64(d):
    return base64.urlsafe_b64encode(json.dumps(d).encode()).rstrip(b"=").decode()


class H(BaseHTTPRequestHandler):
    def send(self, code, body=None, headers=()):
        data = json.dumps(body).encode() if body is not None else b""
        self.send_response(code)
        for k, v in headers:
            self.send_header(k, v)
        if body is not None:
            self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        u = urllib.parse.urlparse(self.path)
        q = dict(urllib.parse.parse_qsl(u.query))
        if u.path == "/.well-known/openid-configuration":
            return self.send(200, {"issuer": ISSUER, "authorization_endpoint": ISSUER + "/authorize",
                                   "token_endpoint": ISSUER + "/token", "jwks_uri": ISSUER + "/jwks"})
        if u.path == "/authorize":
            if q.get("client_id") != CLIENT_ID or q.get("code_challenge_method") != "S256" or not q.get("mock_user"):
                return self.send(400, {"error": "invalid_request"})
            code = secrets.token_urlsafe(16)
            CODES[code] = {"user": q["mock_user"], "nonce": q.get("nonce", ""), "challenge": q.get("code_challenge", ""),
                           "redirect": q.get("redirect_uri", "")}
            sep = "&" if "?" in q["redirect_uri"] else "?"
            loc = q["redirect_uri"] + sep + urllib.parse.urlencode({"code": code, "state": q.get("state", "")})
            return self.send(302, None, [("Location", loc)])
        return self.send(404, {"error": "not_found"})

    def do_POST(self):
        if self.path != "/token":
            return self.send(404, {"error": "not_found"})
        n = int(self.headers.get("Content-Length") or 0)
        f = dict(urllib.parse.parse_qsl(self.rfile.read(n).decode()))
        c = CODES.pop(f.get("code", ""), None)
        if not c or f.get("client_id") != CLIENT_ID or f.get("client_secret") != SECRET or f.get("redirect_uri") != c["redirect"]:
            return self.send(400, {"error": "invalid_grant"})
        proof = base64.urlsafe_b64encode(hashlib.sha256(f.get("code_verifier", "").encode()).digest()).rstrip(b"=").decode()
        if proof != c["challenge"]:
            return self.send(400, {"error": "invalid_grant", "error_description": "PKCE verifier does not match"})
        now = int(time.time())
        claims = {"iss": ISSUER, "aud": CLIENT_ID, "sub": hashlib.sha256(c["user"].encode()).hexdigest()[:20], "iat": now,
                  "exp": now + 300, "nonce": c["nonce"], "email": c["user"], "email_verified": True}
        return self.send(200, {"access_token": secrets.token_urlsafe(16), "token_type": "Bearer", "expires_in": 300,
                               "id_token": b64({"alg": "RS256", "typ": "JWT"}) + "." + b64(claims) + ".c2ln"})

    def log_message(self, *a):
        pass


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), H).serve_forever()
