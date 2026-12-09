# SPDX-License-Identifier: GPL-3.0-or-later
"""CalDAV / CardDAV access to Radicale ([dav] host/port, default 127.0.0.1:5232), always as the signed-in user (owner_only rights).

Radicale creates each user's "calendar" and "contacts" collections on first access (predefined_collections).
"""
import base64
import http.client
import re
import urllib.parse
import xml.etree.ElementTree as ET
from . import config

NS = {"d": "DAV:", "c": "urn:ietf:params:xml:ns:caldav", "card": "urn:ietf:params:xml:ns:carddav",
      "ical": "http://apple.com/ns/ical/", "cs": "http://calendarserver.org/ns/"}
SAFE_NAME = re.compile(r"^[A-Za-z0-9._@+-]{1,200}$")


class DavError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status


def _q(user):
    return urllib.parse.quote(user, safe="@")


def request(user, password, method, path, body=None, headers=None, depth=None):
    h = {"Authorization": "Basic " + base64.b64encode(("%s:%s" % (user, password)).encode()).decode()}
    if depth is not None:
        h["Depth"] = str(depth)
    if body is not None and isinstance(body, str):
        body = body.encode()
    h.update(headers or {})
    conn = http.client.HTTPConnection(config.DAV_HOST, config.DAV_PORT, timeout=30)
    try:
        conn.request(method, path, body=body, headers=h)
        r = conn.getresponse()
        data = r.read()
        return r.status, dict((k.lower(), v) for k, v in r.getheaders()), data
    except OSError as e:
        raise DavError(503, "Calendar server not reachable: %s" % e)
    finally:
        conn.close()


def _check(status, data, what):
    if status == 401:
        raise DavError(401, "The calendar server did not accept the password")
    if status >= 400:
        raise DavError(502, "%s failed (%d): %s" % (what, status, data[:200].decode("utf-8", "replace")))


def collections(user, password):
    """[{name, href, kind: calendar|addressbook, displayname, color}] of the user's own collections."""
    body = ('<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:ical="http://apple.com/ns/ical/" xmlns:cs="http://calendarserver.org/ns/">'
            "<d:prop><d:resourcetype/><d:displayname/><ical:calendar-color/><cs:getctag/></d:prop></d:propfind>")
    st, _, data = request(user, password, "PROPFIND", "/%s/" % _q(user), body, {"Content-Type": "application/xml"}, depth=1)
    _check(st, data, "Listing calendars")
    out = []
    for resp in ET.fromstring(data).findall("d:response", NS):
        href = resp.findtext("d:href", "", NS)
        prop = resp.find("d:propstat/d:prop", NS)
        if prop is None:
            continue
        rt = prop.find("d:resourcetype", NS)
        kind = "calendar" if rt is not None and rt.find("c:calendar", NS) is not None else \
               "addressbook" if rt is not None and rt.find("card:addressbook", NS) is not None else None
        if not kind:
            continue
        name = urllib.parse.unquote(href.rstrip("/").rsplit("/", 1)[-1])
        out.append({"name": name, "href": href, "kind": kind, "displayname": prop.findtext("d:displayname", "", NS) or name,
                    "color": (prop.findtext("ical:calendar-color", "", NS) or "")[:7] or None, "ctag": prop.findtext("cs:getctag", "", NS)})
    return out


def coll_path(user, name):
    if not SAFE_NAME.match(name):
        raise DavError(400, "Bad collection name")
    return "/%s/%s/" % (_q(user), urllib.parse.quote(name))


def item_path(user, coll, uid, ext):
    safe = re.sub(r"[^A-Za-z0-9._@-]", "_", uid)[:150]
    return coll_path(user, coll) + safe + ext


def calendar_query(user, password, coll, start_utc, end_utc):
    """Raw iCalendar texts of objects overlapping [start, end) (recurring ones included): [(href, etag, ics)]."""
    fmt = lambda d: d.strftime("%Y%m%dT%H%M%SZ")
    body = ('<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            "<d:prop><d:getetag/><c:calendar-data/></d:prop>"
            '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            '<c:time-range start="%s" end="%s"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>' % (fmt(start_utc), fmt(end_utc)))
    st, _, data = request(user, password, "REPORT", coll_path(user, coll), body, {"Content-Type": "application/xml"}, depth=1)
    _check(st, data, "Reading the calendar")
    return _multistatus_items(data, "c:calendar-data")


def address_query(user, password, coll):
    body = ('<?xml version="1.0"?><card:addressbook-query xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
            "<d:prop><d:getetag/><card:address-data/></d:prop></card:addressbook-query>")
    st, _, data = request(user, password, "REPORT", coll_path(user, coll), body, {"Content-Type": "application/xml"}, depth=1)
    _check(st, data, "Reading contacts")
    return _multistatus_items(data, "card:address-data")


def _multistatus_items(data, tag):
    out = []
    for resp in ET.fromstring(data).findall("d:response", NS):
        prop = resp.find("d:propstat/d:prop", NS)
        if prop is None:
            continue
        text = prop.findtext(tag, None, NS)
        if text:
            out.append((resp.findtext("d:href", "", NS), (prop.findtext("d:getetag", "", NS) or "").strip('"'), text))
    return out


def get(user, password, path):
    st, h, data = request(user, password, "GET", path)
    if st == 404:
        return None, None
    _check(st, data, "Reading an item")
    return data.decode("utf-8", "replace"), (h.get("etag") or "").strip('"')


def put(user, password, path, text, ctype, etag=None, create_only=False):
    headers = {"Content-Type": ctype + "; charset=utf-8"}
    if etag:
        headers["If-Match"] = '"%s"' % etag
    elif create_only:
        headers["If-None-Match"] = "*"
    st, h, data = request(user, password, "PUT", path, text, headers)
    if st == 412:
        raise DavError(409, "It was changed somewhere else meanwhile. Reload and try again.")
    _check(st, data, "Saving")
    return (h.get("etag") or "").strip('"')


def delete(user, password, path):
    st, _, data = request(user, password, "DELETE", path)
    if st not in (200, 204, 404):
        _check(st, data, "Deleting")
