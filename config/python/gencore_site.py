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

Database connections (db_connect): on a single server, root over the local socket (or the given user on
127.0.0.1). In Docker the environment names the server instead: GENCORE_DB_HOST, GENCORE_DB_PORT, and for
maintenance jobs GENCORE_DB_USER / GENCORE_DB_PASSWORD.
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


def brand_names(app="", org=""):
    """(app name, organisation) that people see: the panel's Branding values when set, else the customer's own mail
    domain ("company.org Mail"). Our product name is never the default: it belongs to the super admin's screens."""
    org = (org or "").strip() or SITE["PRIMARY_DOMAIN"]
    return (app or "").strip() or org + " Mail", org


def db_connect(database, user=None, password=None, **kw):
    """pymysql connection to `database`; see the module notes for where it goes."""
    import pymysql  # only scripts that use the database need it
    kw.setdefault("charset", "utf8mb4")
    host = os.environ.get("GENCORE_DB_HOST")
    if host:
        return pymysql.connect(host=host, port=int(os.environ.get("GENCORE_DB_PORT", "3306")), database=database,
                               user=user or os.environ.get("GENCORE_DB_USER", "gencore_maint"),
                               password=password if user else os.environ.get("GENCORE_DB_PASSWORD", ""), **kw)
    if user:
        if not os.path.exists("/run/mysqld/mysqld.sock") and os.path.exists("/root/.my.cnf"):
            # Docker controller: the database is another container; root's client file names it (the user and
            # password given here win over the file's)
            return pymysql.connect(read_default_file="/root/.my.cnf", user=user, password=password or "",
                                   database=database, **kw)
        return pymysql.connect(host="127.0.0.1", port=3306, user=user, password=password or "", database=database, **kw)
    if not os.path.exists("/run/mysqld/mysqld.sock") and os.path.exists("/root/.my.cnf"):
        # Docker controller: helpers run with a clean environment; root's client file names the database server
        return pymysql.connect(read_default_file="/root/.my.cnf", database=database, **kw)
    return pymysql.connect(unix_socket="/run/mysqld/mysqld.sock", user="root", database=database, **kw)
