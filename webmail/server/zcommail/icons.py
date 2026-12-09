# SPDX-License-Identifier: GPL-3.0-or-later
"""Folder logos: the website icon of the organisation that usually sends the mail in a folder.

folder_domains() looks at the senders of the last messages in each of the user's own folders and picks the most common
outside domain (e.g. the "Akamai" folder -> akamai.com). icon() fetches that site's icon once, server side, and caches it,
so the user's browser never contacts the other site.

Safety: sender domains come from email, i.e. from outsiders. Fetches only go to https:443 on addresses that are public
(no loopback/private/link-local, checked after DNS and pinned for the connection, also on every redirect), responses
are size-limited and must be a real raster image (PNG/ICO/GIF/JPEG/WebP; never SVG). The API only serves domains that
are in a signed-in user's own folder map.
"""
import collections
import http.client
import ipaddress
import os
import re
import socket
import ssl
import threading
import time
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit

from . import config, imap

DIR = "/var/lib/zcom-mail/icons"
OWN = {"zcomnetworks.com.pk", "gisnetwork.net", "earthlinkbroadband.com.pk", "elb.com.pk"} | set(config.DOMAINS)
SLD = {"com", "net", "org", "gov", "edu", "co", "ac", "gob", "or", "ne", "go", "web"}
DOMAIN_RE = re.compile(r"^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$")
MAX_BYTES = 300 * 1024
MAP_TTL = 6 * 3600
ICON_TTL = 7 * 86400
MISS_TTL = 86400
UA = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36 ZMail-icons"

# Folder names that are well-known organisations (checked against the web, Nov 2026). Used when the folder's own
# senders don't settle it, e.g. folders that hold mostly our own replies or no outside mail at all.
KNOWN = {
    "abuseipdb": "abuseipdb.com", "akamai": "akamai.com", "apnic": "apnic.net", "ripe": "ripe.net", "arin": "arin.net",
    "radb": "radb.net", "cloudflare": "cloudflare.com", "cogent": "cogentco.com", "google": "google.com", "gmail": "gmail.com",
    "meta": "meta.com", "facebook": "facebook.com", "metafacebook": "facebook.com", "maxmind": "maxmind.com",
    "ptcl": "ptcl.com.pk", "pta": "pta.gov.pk", "nayatel": "nayatel.com", "transworld": "tw1.com", "twa": "tw1.com",
    "supernet": "supernet-technologies.com", "visiontelecom": "visiontelecom.com.pk", "zong": "zong.com.pk",
    "jazz": "jazz.com.pk", "telenor": "telenor.com.pk", "nexlinx": "nexlinx.net.pk", "sycomp": "sycomp.com",
    "earthlink": "earthlinkbroadband.com.pk", "internal": "zcomnetworks.com.pk", "zcom": "zcomnetworks.com.pk",
    "gisnetwork": "gisnetwork.net", "elb": "elb.com.pk", "microsoft": "microsoft.com", "cisco": "cisco.com",
    "juniper": "juniper.net", "mikrotik": "mikrotik.com", "hurricaneelectric": "he.net", "peeringdb": "peeringdb.com",
}
FALLBACK = ("https://icons.duckduckgo.com/ip3/%s.ico",)   # public icon service for sites that refuse direct fetches

_maps = {}            # acct -> (time, {folder: domain})
_lock = threading.Lock()
_fetching = {}        # domain -> Lock, so one domain is fetched once at a time


def base_domain(host):
    parts = host.lower().strip(".").split(".")
    if len(parts) >= 3 and parts[-2] in SLD and len(parts[-1]) == 2:
        return ".".join(parts[-3:])
    return ".".join(parts[-2:])


def folder_domains(c, acct):
    flist = imap.folders(c)
    sig = tuple(sorted(f["name"] for f in flist))    # a new folder or a newly shared mailbox rebuilds the map
    with _lock:
        hit = _maps.get(acct)
    if hit and time.time() - hit[0] < MAP_TTL and hit[2] == sig:
        return hit[1]
    out = {}
    for f in flist:
        if f["role"]:
            continue
        key = re.sub(r"[^a-z0-9]", "", f["label"].lower())
        if not f["total"]:
            if key in KNOWN:
                out[f["name"]] = KNOWN[key]
            continue
        try:
            c.select_folder(f["name"], readonly=True)
            uids = c.search(["ALL"])[-200:]
            cnt = collections.Counter()
            for _uid, d in c.fetch(uids, [b"ENVELOPE"]).items():
                env = d.get(b"ENVELOPE")
                frm = imap._addr_list(env.from_ if env else None)
                host = frm[0]["email"].rsplit("@", 1)[-1].lower() if frm and "@" in frm[0]["email"] else ""
                if "." in host:
                    dom = base_domain(host)
                    if dom not in OWN and DOMAIN_RE.match(dom):
                        cnt[dom] += 1
            # 1) a well-known organisation name
            named = [d for d, _n in cnt.most_common() if len(key) >= 3 and key in d.replace("-", "").replace(".", "")]
            if key in KNOWN:
                out[f["name"]] = KNOWN[key]
            # 2) an outside sender domain that matches the folder name (e.g. Cogent -> cogentco.com)
            elif named:
                out[f["name"]] = named[0]
            # 3) otherwise the clearly most common outside sender
            elif cnt:
                dom, n = cnt.most_common(1)[0]
                if n >= 3 and n >= sum(cnt.values()) * 0.4:
                    out[f["name"]] = dom
        except Exception:  # noqa: BLE001  (one odd folder must not break the rest)
            if key in KNOWN:
                out[f["name"]] = KNOWN[key]
            continue
    with _lock:
        _maps[acct] = (time.time(), out, sig)
    return out


def allowed(accounts, domain):
    with _lock:
        return any(domain in (_maps.get(a) or (0, {}))[1].values() for a in accounts)


# ── fetching ────────────────────────────────────────────────────────

def _public_ip(host):
    ips = {i[4][0] for i in socket.getaddrinfo(host, 443, proto=socket.IPPROTO_TCP)}
    if not ips or not all(ipaddress.ip_address(ip.split("%")[0]).is_global for ip in ips):
        raise ValueError("not a public address")
    return sorted(ips)[0]


def _get(url):
    """GET over https to a public address only; follows up to 3 redirects. Returns (body, content_type, final_url)."""
    for _ in range(4):
        u = urlsplit(url)
        if u.scheme != "https" or not u.hostname or u.port not in (None, 443) or not DOMAIN_RE.match(u.hostname.lower()):
            raise ValueError("refused url")
        ip = _public_ip(u.hostname)
        raw = socket.create_connection((ip, 443), timeout=6)
        conn = http.client.HTTPSConnection(u.hostname, timeout=6)
        conn.sock = ssl.create_default_context().wrap_socket(raw, server_hostname=u.hostname)
        try:
            conn.request("GET", (u.path or "/") + ("?" + u.query if u.query else ""),
                         headers={"User-Agent": UA, "Accept": "text/html,image/*;q=0.9,*/*;q=0.5"})
            r = conn.getresponse()
            if r.status in (301, 302, 303, 307, 308) and r.getheader("Location"):
                url = urljoin(url, r.getheader("Location"))
                continue
            if r.status != 200:
                raise ValueError("HTTP %d" % r.status)
            body = r.read(MAX_BYTES + 1)
            if len(body) > MAX_BYTES:
                raise ValueError("too big")
            return body, (r.getheader("Content-Type") or "").split(";")[0].strip().lower(), url
        finally:
            conn.close()
    raise ValueError("too many redirects")


def _image_type(b):
    if b.startswith(b"\x89PNG\r\n\x1a\n"):
        return "image/png"
    if b[:4] == b"\x00\x00\x01\x00":
        return "image/x-icon"
    if b[:6] in (b"GIF87a", b"GIF89a"):
        return "image/gif"
    if b[:3] == b"\xff\xd8\xff":
        return "image/jpeg"
    if b[:4] == b"RIFF" and b[8:12] == b"WEBP":
        return "image/webp"
    return None


class _Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.icons = []

    def handle_starttag(self, tag, attrs):
        if tag != "link":
            return
        a = {k: (v or "") for k, v in attrs}
        rel = a.get("rel", "").lower()
        if "icon" not in rel or not a.get("href") or a.get("type", "").endswith("svg+xml") or a["href"].lower().split("?")[0].endswith(".svg"):
            return
        size = max([int(x) for x in re.findall(r"(\d+)x\d+", a.get("sizes", ""))] or [0])
        score = (180 if "apple-touch-icon" in rel else 0) + min(size, 256)
        self.icons.append((score, a["href"]))


def _find(domain):
    tried = set()
    for host in (domain, "www." + domain):
        try:
            html, ctype, final = _get("https://%s/" % host)
        except Exception:
            continue
        cands = []
        if "html" in ctype:
            p = _Links()
            try:
                p.feed(html[:300000].decode("utf-8", "replace"))
            except Exception:
                pass
            cands = [urljoin(final, h) for _s, h in sorted(p.icons, reverse=True)]
        cands.append(urljoin(final, "/favicon.ico"))
        for url in cands[:5]:
            if url in tried:
                continue
            tried.add(url)
            try:
                body, _ct, _f = _get(url)
            except Exception:
                continue
            kind = _image_type(body)
            if kind and len(body) > 64:
                return body, kind
    for svc in FALLBACK:
        try:
            body, _ct, _f = _get(svc % domain)
        except Exception:
            continue
        if _image_type(body) and len(body) > 64:
            return body, _image_type(body)
    return None


def icon(domain):
    """(bytes, content_type) for the domain's icon, or None. Cached on disk (misses for a day)."""
    os.makedirs(DIR, mode=0o700, exist_ok=True)
    path = os.path.join(DIR, domain)
    for suffix, ttl in ((".img", ICON_TTL), (".none", MISS_TTL)):
        f = path + suffix
        if os.path.exists(f) and time.time() - os.path.getmtime(f) < ttl:
            if suffix == ".none":
                return None
            body = open(f, "rb").read()
            return body, _image_type(body) or "application/octet-stream"
    with _lock:
        lk = _fetching.setdefault(domain, threading.Lock())
    with lk:
        res = _find(domain)
        for old in (path + ".img", path + ".none"):
            if os.path.exists(old):
                os.remove(old)
        if res:
            with open(path + ".img", "wb") as fh:
                fh.write(res[0])
        else:
            open(path + ".none", "w").close()
        return res
