# SPDX-License-Identifier: GPL-3.0-or-later
"""Site settings shared by every GenCore script and the webmail (roadmap F-03).

One file, /etc/gencore/site.conf, with KEY=value lines (also valid for PHP parse_ini_file and bash `source`).
Every key has a default derived from the host, so a fresh install works without the file:

  HOSTNAME        mail server name                      default: `hostname -f`
  PRIMARY_DOMAIN  main mail domain                      default: HOSTNAME without its first label
  ADMIN_EMAIL     sender/receiver of system mail        default: postmaster@PRIMARY_DOMAIN
  PUBLIC_IPS      this server's public IPs (comma list) default: empty (reputation checks skipped)
  OFFICE_NETS     networks shown as "office" (commas)   default: private ranges
  TIMEZONE        IANA zone for reports and times       default: system zone

Installed to /usr/local/lib/python3/dist-packages so `python3 -I` scripts can import it.
"""
import ipaddress
import os
import socket

PATH = os.environ.get("GENCORE_SITE_CONF", "/etc/gencore/site.conf")
PRIVATE = ["10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"]


def _read(path):
    vals = {}
    try:
        with open(path, encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith(("#", ";")) or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                vals[k.strip()] = v.strip().strip('"').strip("'")
    except OSError:
        pass
    return vals


def _system_tz():
    try:
        link = os.readlink("/etc/localtime")
        return link.split("zoneinfo/", 1)[1]
    except (OSError, IndexError):
        return "UTC"


def _list(v):
    return [x.strip() for x in (v or "").replace(";", ",").split(",") if x.strip()]


def load(path=PATH):
    raw = _read(path)
    host = raw.get("HOSTNAME") or socket.getfqdn()
    domain = raw.get("PRIMARY_DOMAIN") or (host.split(".", 1)[1] if host.count(".") >= 2 else host)
    s = {
        "HOSTNAME": host.lower(),
        "PRIMARY_DOMAIN": domain.lower(),
        "ADMIN_EMAIL": (raw.get("ADMIN_EMAIL") or "postmaster@" + domain).lower(),
        "PUBLIC_IPS": [str(ipaddress.ip_address(x)) for x in _list(raw.get("PUBLIC_IPS"))],
        "OFFICE_NETS": [str(ipaddress.ip_network(x, strict=False)) for x in (_list(raw.get("OFFICE_NETS")) or PRIVATE)],
        "TIMEZONE": raw.get("TIMEZONE") or _system_tz(),
    }
    return s


SITE = load()
