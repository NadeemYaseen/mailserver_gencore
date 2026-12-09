# SPDX-License-Identifier: GPL-3.0-or-later
"""Personal contacts as vCards in the user's CardDAV address book (Radicale "contacts"), so phones can sync them.
Contacts saved by phase 3 in the zcommail.contacts table are moved into the address book the first time they are read.
A contact's id is its file name in the address book (phones choose their own names, so it is not always <uid>.vcf).
"""
import re
import secrets
import urllib.parse

import vobject

from . import dav, db

COLL = "contacts"
ID_RE = re.compile(r"^[A-Za-z0-9._@+-]{1,200}$")


def _get(card, name):
    try:
        v = getattr(card, name).value
        return v[0] if isinstance(v, list) and v else (v if isinstance(v, str) else str(v))
    except AttributeError:
        return ""


def _path(user, cid):
    if not ID_RE.match(cid or ""):
        raise dav.DavError(400, "Bad contact id")
    return dav.coll_path(user, COLL) + urllib.parse.quote(cid)


def to_json(text, href, etag):
    try:
        card = vobject.readOne(text)
    except Exception:
        return None
    org = ""
    try:
        org = " ".join(x for x in card.org.value if x) if isinstance(card.org.value, list) else str(card.org.value)
    except AttributeError:
        pass
    return {"id": urllib.parse.unquote(href.rstrip("/").rsplit("/", 1)[-1]), "etag": etag, "uid": _get(card, "uid"),
            "name": _get(card, "fn"), "email": _get(card, "email"), "company": org, "title": _get(card, "title"),
            "phone": _get(card, "tel"), "notes": _get(card, "note")}


def to_vcard(uid, c):
    card = vobject.vCard()
    card.add("uid").value = uid
    name = c.get("name") or c.get("email") or "Contact"
    card.add("fn").value = name
    parts = name.split()
    card.add("n").value = vobject.vcard.Name(family=parts[-1] if len(parts) > 1 else "", given=" ".join(parts[:-1]) if len(parts) > 1 else name)
    if c.get("email"):
        e = card.add("email")
        e.value = c["email"]
        e.type_param = "INTERNET"
    if c.get("company"):
        card.add("org").value = [c["company"]]
    if c.get("title"):
        card.add("title").value = c["title"]
    if c.get("phone"):
        t = card.add("tel")
        t.value = c["phone"]
        t.type_param = "CELL"
    if c.get("notes"):
        card.add("note").value = c["notes"]
    return card.serialize()


def migrate(user, password):
    for r in db.q("SELECT * FROM contacts WHERE owner=%s", (user,)):
        uid = "zcm-%d-%s" % (r["id"], secrets.token_hex(4))
        dav.put(user, password, _path(user, uid + ".vcf"), to_vcard(uid, r), "text/vcard", create_only=True)
        db.run("DELETE FROM contacts WHERE id=%s", (r["id"],))


def list_all(user, password):
    migrate(user, password)
    out = [c for c in (to_json(t, h, e) for h, e, t in dav.address_query(user, password, COLL)) if c]
    out.sort(key=lambda c: ((c["name"] or c["email"]).lower()))
    return out


def create(user, password, c):
    uid = "zcm-%s" % secrets.token_hex(10)
    dav.put(user, password, _path(user, uid + ".vcf"), to_vcard(uid, c), "text/vcard", create_only=True)
    return uid + ".vcf"


def update(user, password, cid, c):
    path = _path(user, cid)
    text, etag = dav.get(user, password, path)
    if text is None:
        raise dav.DavError(404, "Contact not found")
    old = to_json(text, path, etag) or {}
    dav.put(user, password, path, to_vcard(old.get("uid") or cid.rsplit(".", 1)[0], c), "text/vcard", etag=etag)


def remove(user, password, cid):
    dav.delete(user, password, _path(user, cid))
