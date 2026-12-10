# SPDX-License-Identifier: GPL-3.0-or-later
"""Booking agent for rooms and equipment (roadmap I-05). Run by the task loop as root, every minute.

A resource is a mailbox listed in emailpanel.resources. People book it by inviting its address to a meeting, from
the webmail, Outlook, Apple Calendar or any other app. For each new invitation in the resource's Inbox the agent:

  * REQUEST: checks the time against the resource's calendar (every occurrence of a repeating meeting, up to
    max_days ahead). Free (or conflicts = allow): the meeting is put in the resource's calendar and the organiser
    gets "Accepted". Busy, too far ahead, or from outside the organisation (unless allow_outside): "Declined", with
    the reason.
  * CANCEL: the meeting is removed from the resource's calendar.

Every answer is recorded in emailpanel.resource_bookings for the admin panel (Rooms & equipment). The Inbox is opened
with `doveadm exec imap` (no password); the calendar with the resource's own random password
(emailpanel.resources.secret), because Radicale checks passwords over IMAP.
"""
import datetime as dt
import email
import email.policy
import shlex
import smtplib
import sys
import time

from icalendar import Calendar
from imapclient import IMAPClient

from . import calendars, config, dav, db

UTC = dt.timezone.utc
COLL = "calendar"


class _Doveadm(IMAPClient):
    def _set_read_timeout(self):   # a pipe has no socket timeout
        pass


def _open(user):
    return _Doveadm("doveadm exec imap -u " + shlex.quote(user), stream=True, ssl=False)


def _utc(v):
    """A DTSTART/DTEND value as an aware UTC datetime (all-day dates start at midnight UTC)."""
    if isinstance(v, dt.datetime):
        return (v if v.tzinfo else v.replace(tzinfo=UTC)).astimezone(UTC)
    return dt.datetime(v.year, v.month, v.day, tzinfo=UTC)


def _span(ev):
    s = ev.get("dtstart").dt
    if ev.get("dtend") is not None:
        e = ev.get("dtend").dt
    elif ev.get("duration") is not None:
        e = s + ev.get("duration").dt
    else:
        e = s + (dt.timedelta(days=1) if not isinstance(s, dt.datetime) else dt.timedelta(0))
    return _utc(s), _utc(e)


def _local_domains():
    return set(config.DOMAINS)     # [mail] domains in config.ini: every domain this server hosts


def _invite(raw):
    """(method, Calendar, master VEVENT) of the first calendar part, or None."""
    msg = email.message_from_bytes(raw, policy=email.policy.default)
    for part in msg.walk():
        if part.get_content_type() not in ("text/calendar", "application/ics"):
            continue
        try:
            cal = Calendar.from_ical(part.get_payload(decode=True) or b"")
        except Exception:  # noqa: BLE001
            continue
        evs = [c for c in cal.walk("VEVENT")]
        if not evs:
            continue
        master = next((e for e in evs if e.get("recurrence-id") is None), evs[0])
        return str(cal.get("method") or "REQUEST").upper(), cal, master
    return None


def _occurrences(cal, ev, horizon):
    """[(start, end)] of the request: every occurrence up to the horizon (max 400), or the single time."""
    if ev.get("rrule") is None:
        return [_span(ev)]
    now = dt.datetime.now(UTC)
    out = []
    try:
        import recurring_ical_events
        for o in recurring_ical_events.of(cal).between(now - dt.timedelta(days=1), horizon):
            out.append(_span(o))
            if len(out) >= 400:
                break
    except Exception:  # noqa: BLE001
        out = [_span(ev)]
    return out or [_span(ev)]


def _busy(room, secret, uid, spans):
    """The first existing booking that overlaps one of the spans (other than the same meeting), or None."""
    if not spans:
        return None
    lo, hi = min(s for s, _ in spans), max(e for _, e in spans)
    for _href, _etag, ics in dav.calendar_query(room, secret, COLL, lo, hi):
        try:
            occ = calendars.expand(ics, lo, hi)
        except Exception:  # noqa: BLE001
            continue
        for o in occ:
            if (str(o.get("uid") or "") == uid or str(o.get("transp") or "").upper() == "TRANSPARENT"
                    or str(o.get("status") or "").upper() == "CANCELLED"):
                continue
            s, e = _span(o)
            for a, b in spans:
                if s < b and a < e:
                    return o, s
    return None


def _reply(res, ev, organizer, partstat, why):
    """Send METHOD:REPLY to the organiser through the local relay."""
    rv = calendars.reply_vevent(ev, res["email"], res["name"], partstat)
    if why:
        rv.add("comment", why)
    out = Calendar()
    out.add("prodid", "-//GenCore//Resources//EN")
    out.add("version", "2.0")
    out.add("method", "REPLY")
    out.add_component(rv)
    word = "Accepted" if partstat == "ACCEPTED" else "Declined"
    summary = str(ev.get("summary") or "Meeting")
    text = "%s has %s your meeting.\n\n%s%s" % (res["name"], word.lower(), calendars._when_text(ev), ("\n\n" + why) if why else "")
    msg = calendars.itip_message(res["email"], res["name"], [{"email": organizer, "name": ""}], out, "REPLY", "%s: %s" % (word, summary), text)
    with smtplib.SMTP(config.RELAY_HOST, config.RELAY_PORT, timeout=60) as s:
        s.ehlo("localhost")
        s.sendmail(res["email"], [organizer], msg.as_bytes())


def _record(res, ev, organizer, state, reason, recurring):
    s, e = _span(ev)
    db.run("INSERT INTO emailpanel.resource_bookings (resource_id, uid, summary, organizer, starts, ends, recurring, state, reason, ts) "
           "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
           (res["id"], str(ev.get("uid") or "")[:255], str(ev.get("summary") or "")[:255], organizer[:255], int(s.timestamp()),
            int(e.timestamp()), 1 if recurring else 0, state, reason[:255], int(time.time())))


def handle(res, raw, local_domains):
    """Answer one message. Returns a short note for the log, or None when it is not an invitation."""
    inv = _invite(raw)
    if not inv:
        return None
    method, cal, ev = inv
    uid = str(ev.get("uid") or "")
    organizer = calendars._addr(ev.get("organizer")) if ev.get("organizer") is not None else ""
    if not uid or not organizer or organizer.lower() == res["email"].lower():
        return "skipped (no organiser or uid)"
    path = dav.item_path(res["email"], COLL, uid, ".ics")
    if method == "CANCEL":
        try:
            dav.delete(res["email"], res["secret"], path)
        except dav.DavError:
            pass
        db.run("UPDATE emailpanel.resource_bookings SET state = 'cancelled', ts = %s WHERE resource_id = %s AND uid = %s AND state = 'accepted'",
               (int(time.time()), res["id"], uid[:255]))
        return "cancelled %s" % uid
    if method != "REQUEST":
        return None
    recurring = ev.get("rrule") is not None
    why = ""
    if not res["allow_outside"] and organizer.rsplit("@", 1)[-1].lower() not in local_domains:
        why = "Only people in the organisation can book %s." % res["name"]
    horizon = dt.datetime.now(UTC) + dt.timedelta(days=int(res["max_days"] or 180))
    spans = _occurrences(cal, ev, horizon)
    if not why and spans[0][0] > horizon:
        why = "%s can be booked at most %d days ahead." % (res["name"], int(res["max_days"]))
    if not why and spans[-1][1] < dt.datetime.now(UTC):
        why = "The meeting is in the past."
    if not why and res["conflicts"] == "decline":
        hit = _busy(res["email"], res["secret"], uid, spans)
        if hit:
            o, when = hit
            why = "%s is already booked at %s (%s)." % (res["name"], when.astimezone(calendars._site_tz()).strftime("%a %d %b %H:%M"),
                                                        str(o.get("summary") or "another meeting"))
    if why:
        _reply(res, ev, organizer, "DECLINED", why)
        _record(res, ev, organizer, "declined", why, recurring)
        return "declined %s: %s" % (uid, why)
    # book: the organiser's calendar object without METHOD, with the resource marked as accepted
    store = Calendar()
    for k, v in cal.items():
        if k.upper() != "METHOD":
            store.add(k, v)
    for comp in cal.subcomponents:
        if comp.name == "VEVENT":
            calendars.set_partstat(comp, res["email"], "ACCEPTED")
        store.add_component(comp)
    dav.put(res["email"], res["secret"], path, store.to_ical().decode(), "text/calendar; charset=utf-8")
    _reply(res, ev, organizer, "ACCEPTED", "")
    db.run("DELETE FROM emailpanel.resource_bookings WHERE resource_id = %s AND uid = %s AND state = 'accepted'", (res["id"], uid[:255]))
    _record(res, ev, organizer, "accepted", "", recurring)
    return "accepted %s" % uid


def run_one(res, local_domains):
    dav.collections(res["email"], res["secret"])     # first sign-in creates the resource's calendar
    c = _open(res["email"])
    try:
        c.select_folder("INBOX")
        for uid in c.search(["UNSEEN"])[:50]:
            raw = c.fetch([uid], [b"BODY.PEEK[]"]).get(uid, {}).get(b"BODY[]") or b""
            try:
                note = handle(res, raw, local_domains)
            except Exception as e:  # noqa: BLE001  (one bad invitation must not block the rest)
                note = "failed: %s" % e
            c.add_flags([uid], [b"\\Seen"])
            if note:
                print("resources: %s %s" % (res["email"], note), file=sys.stderr)
    finally:
        try:
            c.logout()
        except Exception:  # noqa: BLE001
            pass


def run():
    try:
        rows = db.q("SELECT * FROM emailpanel.resources WHERE enabled = 1")
    except Exception:  # noqa: BLE001  (migration 0016 not applied yet)
        return
    if not rows:
        return
    local = _local_domains()
    for res in rows:
        err = ""
        try:
            run_one(res, local)
        except Exception as e:  # noqa: BLE001
            err = str(e)[:255]
            print("resources: %s failed: %s" % (res["email"], e), file=sys.stderr)
        db.run("UPDATE emailpanel.resources SET last_run = %s, last_error = %s WHERE id = %s", (int(time.time()), err, res["id"]))


if __name__ == "__main__":
    run()
