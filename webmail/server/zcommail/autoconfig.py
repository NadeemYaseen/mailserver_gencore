# SPDX-License-Identifier: GPL-3.0-or-later
"""Mail client auto-setup (roadmap M-10): Thunderbird/K-9 autoconfig, Outlook autodiscover, Apple .mobileconfig.

nginx maps the well-known public paths to these routes:
  /mail/config-v1.1.xml, /.well-known/autoconfig/mail/config-v1.1.xml  -> GET  {API}/autoconfig
  /autodiscover/autodiscover.xml, /Autodiscover/Autodiscover.xml       -> POST {API}/autodiscover
  {API}/mobileconfig?email=...                                          (download link in webmail Settings)
They tell a client the server names and ports only; no password or secret is in any of them.
"""
import re
import uuid
from xml.sax.saxutils import escape

from fastapi import APIRouter, Request, Response

from gencore_site import SITE

router = APIRouter()
HOST = SITE["HOSTNAME"]
EMAIL_RE = re.compile(r"^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,253}\.[A-Za-z]{2,63}$")



def _brand():
    """(app name, organisation) from the branding, for the names mail apps show for this account."""
    try:
        from .main import brand   # late: main imports this module
        b = brand()
        return b["app"], b["org"]
    except Exception:  # noqa: BLE001  (used outside the web app)
        from gencore_site import brand_names
        return brand_names()

def _email(value: str) -> str:
    value = (value or "").strip()
    return value if EMAIL_RE.match(value) else ""


def _xml(body: str) -> Response:
    return Response('<?xml version="1.0" encoding="UTF-8"?>\n' + body, media_type="application/xml",
                    headers={"Cache-Control": "public, max-age=3600"})


def autoconfig_xml(email: str) -> str:
    dom = email.split("@", 1)[1] if email else SITE["PRIMARY_DOMAIN"]
    user = escape(email) if email else "%EMAILADDRESS%"
    h = escape(HOST)
    return f"""<clientConfig version="1.1">
  <emailProvider id="{escape(dom)}">
    <domain>{escape(dom)}</domain>
    <displayName>{escape(_brand()[0])}</displayName>
    <displayShortName>{escape(_brand()[1][:15])}</displayShortName>
    <incomingServer type="imap"><hostname>{h}</hostname><port>993</port><socketType>SSL</socketType>
      <username>{user}</username><authentication>password-cleartext</authentication></incomingServer>
    <incomingServer type="pop3"><hostname>{h}</hostname><port>995</port><socketType>SSL</socketType>
      <username>{user}</username><authentication>password-cleartext</authentication></incomingServer>
    <outgoingServer type="smtp"><hostname>{h}</hostname><port>465</port><socketType>SSL</socketType>
      <username>{user}</username><authentication>password-cleartext</authentication></outgoingServer>
    <outgoingServer type="smtp"><hostname>{h}</hostname><port>587</port><socketType>STARTTLS</socketType>
      <username>{user}</username><authentication>password-cleartext</authentication></outgoingServer>
  </emailProvider>
  <addressBook type="carddav"><username>{user}</username><authentication system="http">password-cleartext</authentication>
    <serverURL>https://{h}/dav/</serverURL></addressBook>
  <calendar type="caldav"><username>{user}</username><authentication system="http">password-cleartext</authentication>
    <serverURL>https://{h}/dav/</serverURL></calendar>
</clientConfig>"""


@router.get("/autoconfig")
def autoconfig(emailaddress: str = ""):
    return _xml(autoconfig_xml(_email(emailaddress)))


def autodiscover_xml(email: str) -> str:
    h = escape(HOST)
    proto = lambda kind, port, ssl, enc="": (  # noqa: E731
        f"<Protocol><Type>{kind}</Type><Server>{h}</Server><Port>{port}</Port><LoginName>{escape(email)}</LoginName>"
        f"<DomainRequired>off</DomainRequired><SPA>off</SPA><SSL>{ssl}</SSL>{enc}<AuthRequired>on</AuthRequired></Protocol>")
    return f"""<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
  <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">
    <Account><AccountType>email</AccountType><Action>settings</Action>
      {proto('IMAP', 993, 'on')}
      {proto('SMTP', 465, 'on')}
    </Account>
  </Response>
</Autodiscover>"""


@router.api_route("/autodiscover", methods=["GET", "POST"])
async def autodiscover(request: Request):
    body = (await request.body())[:20000].decode("utf-8", "replace")
    m = re.search(r"<EMailAddress>\s*([^<\s]+)\s*</EMailAddress>", body, re.I)
    return _xml(autodiscover_xml(_email(m.group(1) if m else request.query_params.get("email", ""))))


def mobileconfig(email: str) -> str:
    h = escape(HOST)
    e = escape(email)
    ident = ".".join(reversed(HOST.split(".")))
    uid = lambda s: str(uuid.uuid5(uuid.NAMESPACE_DNS, s + ":" + email)).upper()  # noqa: E731
    return f"""<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>PayloadContent</key><array>
    <dict>
      <key>EmailAccountDescription</key><string>{e}</string>
      <key>EmailAccountName</key><string>{e}</string>
      <key>EmailAccountType</key><string>EmailTypeIMAP</string>
      <key>EmailAddress</key><string>{e}</string>
      <key>IncomingMailServerAuthentication</key><string>EmailAuthPassword</string>
      <key>IncomingMailServerHostName</key><string>{h}</string>
      <key>IncomingMailServerPortNumber</key><integer>993</integer>
      <key>IncomingMailServerUseSSL</key><true/>
      <key>IncomingMailServerUsername</key><string>{e}</string>
      <key>OutgoingMailServerAuthentication</key><string>EmailAuthPassword</string>
      <key>OutgoingMailServerHostName</key><string>{h}</string>
      <key>OutgoingMailServerPortNumber</key><integer>465</integer>
      <key>OutgoingMailServerUseSSL</key><true/>
      <key>OutgoingMailServerUsername</key><string>{e}</string>
      <key>OutgoingPasswordSameAsIncomingPassword</key><true/>
      <key>PayloadDisplayName</key><string>Mail</string>
      <key>PayloadIdentifier</key><string>{ident}.mail</string>
      <key>PayloadType</key><string>com.apple.mail.managed</string>
      <key>PayloadUUID</key><string>{uid('mail')}</string>
      <key>PayloadVersion</key><integer>1</integer>
    </dict>
    <dict>
      <key>CalDAVAccountDescription</key><string>Calendar ({e})</string>
      <key>CalDAVHostName</key><string>{h}</string>
      <key>CalDAVPort</key><integer>443</integer>
      <key>CalDAVPrincipalURL</key><string>/dav/{e}/</string>
      <key>CalDAVUseSSL</key><true/>
      <key>CalDAVUsername</key><string>{e}</string>
      <key>PayloadIdentifier</key><string>{ident}.caldav</string>
      <key>PayloadType</key><string>com.apple.caldav.account</string>
      <key>PayloadUUID</key><string>{uid('caldav')}</string>
      <key>PayloadVersion</key><integer>1</integer>
    </dict>
    <dict>
      <key>CardDAVAccountDescription</key><string>Contacts ({e})</string>
      <key>CardDAVHostName</key><string>{h}</string>
      <key>CardDAVPort</key><integer>443</integer>
      <key>CardDAVPrincipalURL</key><string>/dav/{e}/</string>
      <key>CardDAVUseSSL</key><true/>
      <key>CardDAVUsername</key><string>{e}</string>
      <key>PayloadIdentifier</key><string>{ident}.carddav</string>
      <key>PayloadType</key><string>com.apple.carddav.account</string>
      <key>PayloadUUID</key><string>{uid('carddav')}</string>
      <key>PayloadVersion</key><integer>1</integer>
    </dict>
  </array>
  <key>PayloadDisplayName</key><string>{e}</string>
  <key>PayloadDescription</key><string>Mail, calendar and contacts for {e}. You are asked for your password when you install it.</string>
  <key>PayloadIdentifier</key><string>{ident}.{uid('profile')}</string>
  <key>PayloadOrganization</key><string>{h}</string>
  <key>PayloadRemovalDisallowed</key><false/>
  <key>PayloadType</key><string>Configuration</string>
  <key>PayloadUUID</key><string>{uid('profile')}</string>
  <key>PayloadVersion</key><integer>1</integer>
</dict></plist>"""


@router.get("/mobileconfig")
def apple_profile(email: str = ""):
    e = _email(email)
    if not e:
        return Response("Add ?email=you@example.com", status_code=400, media_type="text/plain")
    return Response('<?xml version="1.0" encoding="UTF-8"?>\n' + mobileconfig(e), media_type="application/x-apple-aspen-config",
                    headers={"Content-Disposition": 'attachment; filename="%s.mobileconfig"' % e.split("@")[0]})


# ── MTA-STS (M-11): https://mta-sts.<domain>/.well-known/mta-sts.txt (RFC 8461) ──────────────────────────────────
# Mode from the panel (Policies -> Secure delivery): none, testing (default) or enforce. Senders such as Gmail then
# only deliver over verified TLS to the listed MX. Cached for a minute.
_sts = {"ts": 0.0, "mode": "testing"}


def _sts_mode():
    import time
    if time.time() - _sts["ts"] > 60:
        mode = "testing"
        try:
            from . import db
            r = db.one("SELECT v FROM emailpanel.branding WHERE k = 'mta_sts_mode'")
            if r and r["v"] in ("none", "testing", "enforce"):
                mode = r["v"]
        except Exception:  # noqa: BLE001  (table or grant missing: the safe default)
            pass
        _sts.update(ts=time.time(), mode=mode)
    return _sts["mode"]


@router.get("/mta-sts")
def mta_sts():
    mode = _sts_mode()
    body = "version: STSv1\nmode: %s\nmx: %s\nmax_age: %d\n" % (mode, SITE["HOSTNAME"], 86400 if mode == "none" else 604800)
    return Response(body, media_type="text/plain", headers={"Cache-Control": "max-age=300"})
