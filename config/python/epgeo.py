# SPDX-License-Identifier: GPL-3.0-or-later
"""Where an IP address is: our own labels first, then an optional MaxMind-format city/ASN database.

    lookup("39.33.1.2") -> {"label": "", "place": "Lahore, Punjab, PK", "isp": "...", "asn": 45669, "cc": "PK",
                            "text": "Lahore, Punjab, PK · ..."}

Labels come from /etc/gencore/site.conf (this server's PUBLIC_IPS, OFFICE_NETS) plus well-known ranges. The databases
are optional (GENCORE_GEO_DIR, default /var/lib/email-panel/geo: city.mmdb, asn.mmdb, e.g. DB-IP Lite); without them
only labels are given. Used by the alerts, the indexer and the DMARC import.
"""
import ipaddress
import os

from gencore_site import SITE

GEO_DIR = os.environ.get("GENCORE_GEO_DIR", "/var/lib/email-panel/geo")
CITY_DB = os.path.join(GEO_DIR, "city.mmdb")
ASN_DB = os.path.join(GEO_DIR, "asn.mmdb")
SELF = "Webmail / this server"
MICROSOFT = ("40.92.0.0/15", "40.96.0.0/13", "40.104.0.0/15", "40.107.0.0/16", "52.96.0.0/14", "52.100.0.0/14",
             "104.47.0.0/17", "2603:1000::/24")


def _labels():
    out = [(ipaddress.ip_network(n), SELF) for n in ["127.0.0.0/8", "::1/128", "172.30.0.0/24"]
           + ["%s/%d" % (ip, 32 if ":" not in ip else 128) for ip in SITE["PUBLIC_IPS"]]]
    private = {"10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"}
    out += [(ipaddress.ip_network(n), "Office") for n in SITE["OFFICE_NETS"] if n not in private]
    out += [(ipaddress.ip_network(n), "Microsoft cloud (Outlook)") for n in MICROSOFT]
    out += [(ipaddress.ip_network("100.64.0.0/10"), "CGNAT (internal)")]
    out += [(ipaddress.ip_network(n), "Private LAN") for n in sorted(private)]
    return out


LABELS = _labels()
_readers = {}
_cache = {}


def _reader(path):
    if path not in _readers:
        try:
            import maxminddb
            _readers[path] = maxminddb.open_database(path) if os.path.exists(path) else None
        except Exception:  # noqa: BLE001  (a missing module or database must never break a caller)
            _readers[path] = None
    return _readers[path]


def _name(d):
    return ((d or {}).get("names") or {}).get("en", "") if isinstance(d, dict) else ""


def lookup(ip_s):
    if ip_s in _cache:
        return _cache[ip_s]
    res = {"label": "", "place": "", "isp": "", "asn": 0, "cc": "", "text": "", "lat": None, "lon": None}
    try:
        ip = ipaddress.ip_address(ip_s)
    except ValueError:
        return res
    res["label"] = next((label for net, label in LABELS if ip.version == net.version and ip in net), "")
    if not (ip.is_private or ip.is_loopback):
        city = _reader(CITY_DB)
        if city:
            try:
                r = city.get(ip_s) or {}
                subs = r.get("subdivisions") or []
                cc = (r.get("country") or {}).get("iso_code", "")
                res["cc"] = cc
                loc = r.get("location") or {}
                if loc.get("latitude") is not None and loc.get("longitude") is not None:
                    res["lat"], res["lon"] = float(loc["latitude"]), float(loc["longitude"])
                res["place"] = ", ".join(p for p in (_name(r.get("city")), _name(subs[0]) if subs else "", cc) if p)
            except Exception:  # noqa: BLE001
                pass
        asn = _reader(ASN_DB)
        if asn:
            try:
                a = asn.get(ip_s) or {}
                res["isp"] = (a.get("autonomous_system_organization") or "")[:60]
                res["asn"] = a.get("autonomous_system_number") or 0
            except Exception:  # noqa: BLE001
                pass
    res["text"] = " · ".join(b for b in (res["label"], res["place"], res["isp"]) if b)
    _cache[ip_s] = res
    return res
