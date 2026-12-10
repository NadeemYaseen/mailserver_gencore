# SPDX-License-Identifier: GPL-3.0-or-later
"""S/MIME (roadmap S-05b): read signed and encrypted mail, sign and encrypt outgoing mail.

- A user's own certificate is the PKCS#12 file (.p12/.pfx) they upload, stored as is (it is encrypted with its own
  password). That password is stored encrypted (AES-256-GCM) with a key in a file outside the database
  (SMIME_KEY_FILE), so a database dump alone cannot open it.
- Other people's certificates are collected from signed mail they send (and from the user's own upload) in
  smime_certs; encrypting to someone needs their certificate.
- The cryptography is done by the openssl command (cms), in a private temporary directory that is removed at once.
"""
import base64
import email
import email.policy
import os
import re
import secrets
import subprocess
import tempfile
import time

from cryptography import x509
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.serialization import pkcs12
from cryptography.x509.oid import NameOID

from . import config, db

KEY_FILE = os.environ.get("GENCORE_SMIME_KEY", "/var/lib/zcom-mail/smime.key")
CA_FILE = "/etc/ssl/certs/ca-certificates.crt"
SIGNED_TYPES = ("multipart/signed",)
P7M = ("application/pkcs7-mime", "application/x-pkcs7-mime")


class SmimeError(Exception):
    """A message the person can act on."""


# ── keys ──────────────────────────────────────────────────────────────

def _server_key():
    try:
        with open(KEY_FILE, "rb") as f:
            k = f.read()
        if len(k) == 32:
            return k
    except FileNotFoundError:
        pass
    k = secrets.token_bytes(32)
    fd = os.open(KEY_FILE, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "wb") as f:
        f.write(k)
    return k


def _seal(text, email_addr):
    n = os.urandom(12)
    return n + AESGCM(_server_key()).encrypt(n, text.encode(), ("smime:" + email_addr).encode())


def _open(blob, email_addr):
    return AESGCM(_server_key()).decrypt(bytes(blob[:12]), bytes(blob[12:]), ("smime:" + email_addr).encode()).decode()


def cert_emails(cert):
    out = []
    try:
        san = cert.extensions.get_extension_for_class(x509.SubjectAlternativeName).value
        out += [e.lower() for e in san.get_values_for_type(x509.RFC822Name)]
    except x509.ExtensionNotFound:
        pass
    out += [a.value.lower() for a in cert.subject.get_attributes_for_oid(NameOID.EMAIL_ADDRESS)]
    return list(dict.fromkeys(out))


def _cn(cert):
    a = cert.subject.get_attributes_for_oid(NameOID.COMMON_NAME)
    return a[0].value if a else ""


def _not_after(cert):
    try:
        return int(cert.not_valid_after_utc.timestamp())
    except AttributeError:  # older cryptography
        return int(cert.not_valid_after.timestamp())


def _remember(address, cert, source):
    pem = cert.public_bytes(serialization.Encoding.PEM).decode()
    na = _not_after(cert)
    if na < time.time():
        return
    db.run("INSERT INTO smime_certs (address, cert_pem, not_after, source, updated) VALUES (%s, %s, %s, %s, %s) "
           "ON DUPLICATE KEY UPDATE cert_pem = IF(VALUES(not_after) >= not_after, VALUES(cert_pem), cert_pem), "
           "not_after = GREATEST(not_after, VALUES(not_after)), source = VALUES(source), updated = VALUES(updated)",
           (address.lower(), pem, na, source, int(time.time())))


def status(acct):
    r = db.one("SELECT subject, not_after, created FROM smime_keys WHERE email = %s", (acct,))
    if not r:
        return {"has": False}
    return {"has": True, "subject": r["subject"], "notAfter": r["not_after"], "created": r["created"]}


def upload(acct, p12_b64, password):
    try:
        data = base64.b64decode(p12_b64 or "", validate=False)
    except ValueError as e:
        raise SmimeError("That is not a certificate file") from e
    if not data or len(data) > 200000:
        raise SmimeError("Choose your certificate file (.p12 or .pfx)")
    try:
        key, cert, extra = pkcs12.load_key_and_certificates(data, (password or "").encode() or None)
    except ValueError as e:
        raise SmimeError("The file could not be opened: check the password") from e
    if key is None or cert is None:
        raise SmimeError("The file has no private key; export it with the key included")
    if acct.lower() not in cert_emails(cert):
        raise SmimeError("This certificate is for %s, not %s" % (", ".join(cert_emails(cert)) or "no email address", acct))
    if _not_after(cert) < time.time():
        raise SmimeError("This certificate has expired")
    db.run("REPLACE INTO smime_keys (email, p12, pass_enc, subject, not_after, created) VALUES (%s, %s, %s, %s, %s, %s)",
           (acct, data, _seal(password or "", acct), _cn(cert) or acct, _not_after(cert), int(time.time())))
    _remember(acct, cert, "own")
    return status(acct)


def remove(acct):
    db.run("DELETE FROM smime_keys WHERE email = %s", (acct,))


def _own(acct):
    r = db.one("SELECT p12, pass_enc FROM smime_keys WHERE email = %s", (acct,))
    if not r:
        return None
    pw = _open(r["pass_enc"], acct)
    key, cert, extra = pkcs12.load_key_and_certificates(bytes(r["p12"]), pw.encode() or None)
    return key, cert, extra or []


def known(addresses):
    """{address: PEM} of the certificates we have, still valid."""
    if not addresses:
        return {}
    rows = db.q("SELECT address, cert_pem FROM smime_certs WHERE not_after > %s AND address IN (%s)"
                % (int(time.time()), ",".join(["%s"] * len(addresses))), tuple(a.lower() for a in addresses))
    return {r["address"]: r["cert_pem"] for r in rows}


# ── openssl ───────────────────────────────────────────────────────────

def _run(args, workdir):
    p = subprocess.run(["openssl", "cms", *args], cwd=workdir, capture_output=True, timeout=60)
    return p.returncode, p.stderr.decode(errors="replace")


def _tmp():
    base = "/dev/shm" if os.access("/dev/shm", os.W_OK) else None
    return tempfile.TemporaryDirectory(prefix="gc-smime-", dir=base)


def _write(d, name, data, mode=0o600):
    path = os.path.join(d, name)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(fd, "wb") as f:
        f.write(data if isinstance(data, bytes) else data.encode())
    return path


def _key_pem(key):
    return key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption())


def _cert_pem(c):
    return c.public_bytes(serialization.Encoding.PEM)


# ── reading ───────────────────────────────────────────────────────────

def _is_p7m(part, kind):
    if part.get_content_type() not in P7M:
        return False
    st = (part.get_param("smime-type") or "").lower()
    name = (part.get_filename() or "").lower()
    if kind == "enveloped":
        return st in ("enveloped-data", "authenveloped-data") or (not st and name.endswith(".p7m"))
    return st == "signed-data"


def _rewrap(outer, inner_bytes):
    """The decrypted / verified inner entity, with the outer message's headers (From, To, Subject...)."""
    inner = email.message_from_bytes(inner_bytes, policy=email.policy.default)
    for k, v in outer.items():
        lk = k.lower()
        if not lk.startswith("content-") and lk != "mime-version" and k not in inner:
            inner[k] = v
    return inner


def unwrap(msg, acct):
    """(message to show, info) for S/MIME mail; other mail comes back unchanged with info None."""
    info = None
    for _ in range(3):   # signed inside encrypted inside signed at most
        ct = msg.get_content_type()
        if ct in SIGNED_TYPES and "pkcs7-signature" in (msg.get_param("protocol") or "").lower() or _is_p7m(msg, "signed"):
            info = info or {}
            msg, sig = _verify(msg)
            info.update(sig)
        elif _is_p7m(msg, "enveloped"):
            info = info or {}
            info["encrypted"] = True
            dec = _decrypt(msg, acct)
            if dec is None:
                info["error"] = info.get("error") or "This message is encrypted for a certificate that is not set up here."
                break
            msg = dec
        else:
            break
    return msg, info


def _verify(msg):
    raw = msg.as_bytes(policy=email.policy.SMTP)
    with _tmp() as d:
        _write(d, "in.eml", raw)
        rc, err = _run(["-verify", "-in", "in.eml", "-inform", "SMIME", "-CAfile", CA_FILE, "-purpose", "smimesign",
                        "-out", "out.eml", "-signer", "signer.pem"], d)
        trusted = rc == 0
        if not trusted:
            rc, err = _run(["-verify", "-noverify", "-in", "in.eml", "-inform", "SMIME", "-out", "out.eml",
                            "-signer", "signer.pem"], d)
        if rc != 0:
            return msg, {"signed": True, "valid": False, "trusted": False, "signer": "",
                         "error": "The signature does not match: the message may have been changed."}
        with open(os.path.join(d, "out.eml"), "rb") as f:
            inner = f.read()
        signer, emails = "", []
        try:
            with open(os.path.join(d, "signer.pem"), "rb") as f:
                cert = x509.load_pem_x509_certificate(f.read())
            emails, signer = cert_emails(cert), _cn(cert)
            frm = email.utils.parseaddr(str(msg.get("From") or ""))[1].lower()
            for a in emails:
                if a == frm or not frm:
                    _remember(a, cert, "signed mail")
        except (OSError, ValueError):
            pass
    frm = email.utils.parseaddr(str(msg.get("From") or ""))[1].lower()
    return _rewrap(msg, inner), {"signed": True, "valid": True, "trusted": trusted, "signer": signer,
                                 "signerEmail": emails[0] if emails else "", "fromMatches": frm in emails}


def _decrypt(msg, acct):
    own = _own(acct)
    if not own:
        return None
    key, cert, _extra = own
    raw = msg.as_bytes(policy=email.policy.SMTP)
    with _tmp() as d:
        _write(d, "in.eml", raw)
        _write(d, "key.pem", _key_pem(key))
        _write(d, "cert.pem", _cert_pem(cert))
        rc, err = _run(["-decrypt", "-in", "in.eml", "-inform", "SMIME", "-recip", "cert.pem", "-inkey", "key.pem",
                        "-out", "out.eml"], d)
        if rc != 0:
            return None
        with open(os.path.join(d, "out.eml"), "rb") as f:
            return _rewrap(msg, f.read())


# ── sending ───────────────────────────────────────────────────────────

_HDR_END = re.compile(rb"\r?\n\r?\n")


def _split(msg):
    """(outer header lines, MIME entity bytes) of a built message: Content-* headers go with the entity."""
    raw = msg.as_bytes(policy=email.policy.SMTP)
    m = _HDR_END.search(raw)
    head, body = raw[:m.start()], raw[m.end():]
    lines, cur = [], b""
    for ln in head.split(b"\r\n"):
        if ln[:1] in (b" ", b"\t") and cur:
            cur += b"\r\n" + ln
        else:
            if cur:
                lines.append(cur)
            cur = ln
    if cur:
        lines.append(cur)
    outer = [ln for ln in lines if not ln.lower().startswith((b"content-", b"mime-version"))]
    entity = b"\r\n".join(ln for ln in lines if ln.lower().startswith(b"content-")) + b"\r\n\r\n" + body
    return outer, entity


def _join(outer, smime_out):
    smime_out = smime_out.replace(b"\r\n", b"\n").replace(b"\n", b"\r\n")
    return b"\r\n".join(outer) + b"\r\n" + smime_out


def protect(acct, msg, rcpts, sign, encrypt):
    """Sign and/or encrypt a built message; returns the new message (EmailMessage)."""
    if not (sign or encrypt):
        return msg
    outer, entity = _split(msg)
    own = _own(acct)
    if sign and not own:
        raise SmimeError("Add your email certificate first (Settings → Email certificate)")
    with _tmp() as d:
        data = entity
        if sign:
            key, cert, extra = own
            _write(d, "key.pem", _key_pem(key))
            _write(d, "cert.pem", _cert_pem(cert))
            _write(d, "in.eml", data)
            args = ["-sign", "-in", "in.eml", "-signer", "cert.pem", "-inkey", "key.pem", "-md", "sha256", "-binary",
                    "-outform", "SMIME", "-out", "signed.eml"]
            if extra:
                _write(d, "chain.pem", b"".join(_cert_pem(c) for c in extra))
                args += ["-certfile", "chain.pem"]
            rc, err = _run(args, d)
            if rc != 0:
                raise SmimeError("The message could not be signed: %s" % err.strip().splitlines()[-1:])
            with open(os.path.join(d, "signed.eml"), "rb") as f:
                data = f.read().replace(b"\r\n", b"\n").replace(b"\n", b"\r\n")
        if encrypt:
            want = list(dict.fromkeys([r.lower() for r in rcpts] + [acct.lower()]))
            have = known(want)
            missing = [a for a in want if a not in have]
            if missing:
                raise SmimeError("No certificate for %s. Ask them to send you a signed message first, or send without "
                                 "encryption." % ", ".join(missing))
            files = [_write(d, "r%d.pem" % i, have[a]) for i, a in enumerate(want)]
            _write(d, "plain.eml", data)
            rc, err = _run(["-encrypt", "-in", "plain.eml", "-aes-256-cbc", "-binary", "-outform", "SMIME",
                            "-out", "enc.eml", *[os.path.basename(f) for f in files]], d)
            if rc != 0:
                raise SmimeError("The message could not be encrypted: %s" % err.strip().splitlines()[-1:])
            with open(os.path.join(d, "enc.eml"), "rb") as f:
                data = f.read()
    return email.message_from_bytes(_join(outer, data), policy=email.policy.SMTP)
