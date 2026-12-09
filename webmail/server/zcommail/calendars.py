# SPDX-License-Identifier: GPL-3.0-or-later
"""Events <-> iCalendar, recurrence expansion and meeting invitations (iTIP over email, RFC 5546/6047).

App event shape (JSON):
  {uid, calendar, acct, title, start, end, allDay, location, description, repeat: none|daily|weekly|monthly|yearly,
   repeatUntil (YYYY-MM-DD|null), reminder (minutes before|null), attendees: [{email, name, status}], organizer: {email, name},
   sequence}
start/end are ISO 8601 with offset for timed events, YYYY-MM-DD for all-day events (end exclusive).
"""
import datetime as dt
import email.utils
import secrets
from email.headerregistry import Address
from email.message import EmailMessage

import recurring_ical_events
from icalendar import Alarm, Calendar, Event, vCalAddress, vText

from . import __version__, config

UTC = dt.timezone.utc
REPEAT = {"daily": "DAILY", "weekly": "WEEKLY", "monthly": "MONTHLY", "yearly": "YEARLY"}
STATUS_WORD = {"ACCEPTED": "Accepted", "TENTATIVE": "Tentative", "DECLINED": "Declined"}


class CalError(Exception):
    pass


def _parse_when(value, all_day):
    if all_day:
        return dt.date.fromisoformat(value[:10])
    d = dt.datetime.fromisoformat(value.replace("Z", "+00:00"))
    if d.tzinfo is None:
        raise CalError("Times must include a time zone")
    return d.astimezone(UTC)


def _iso(v):
    if isinstance(v, dt.datetime):
        if v.tzinfo is None:
            v = v.replace(tzinfo=UTC)
        return v.astimezone(UTC).isoformat()
    return v.isoformat()


def _addr(v):
    s = str(v or "")
    return s[7:] if s.lower().startswith("mailto:") else s


def _cn(v):
    try:
        return str(v.params.get("CN", "")) if hasattr(v, "params") else ""
    except Exception:
        return ""


# ── app event -> VEVENT ─────────────────────────────────────────────

def make_vevent(d, organizer_email, organizer_name, uid=None, sequence=0, method_status=None):
    title = (d.get("title") or "").strip()[:300] or "(no title)"
    all_day = bool(d.get("allDay"))
    start = _parse_when(d["start"], all_day)
    end = _parse_when(d.get("end") or d["start"], all_day)
    if all_day and end <= start:
        end = start + dt.timedelta(days=1)
    if not all_day and end <= start:
        end = start + dt.timedelta(minutes=30)
    ev = Event()
    ev.add("uid", uid or "%s@zcom-mail" % secrets.token_hex(12))
    ev.add("dtstamp", dt.datetime.now(UTC))
    ev.add("summary", title)
    ev.add("dtstart", start)
    ev.add("dtend", end)
    ev.add("sequence", int(sequence))
    if d.get("location"):
        ev.add("location", str(d["location"])[:500])
    if d.get("description"):
        ev.add("description", str(d["description"])[:10000])
    rep = REPEAT.get(d.get("repeat") or "")
    if rep:
        rule = {"freq": rep}
        if d.get("repeatUntil"):
            u = dt.date.fromisoformat(d["repeatUntil"][:10])
            rule["until"] = u if all_day else dt.datetime(u.year, u.month, u.day, 23, 59, 59, tzinfo=UTC)
        ev.add("rrule", rule)
    rem = d.get("reminder")
    if rem not in (None, "", "none"):
        al = Alarm()
        al.add("action", "DISPLAY")
        al.add("description", title)
        al.add("trigger", dt.timedelta(minutes=-int(rem)))
        ev.add_component(al)
    attendees = [a for a in (d.get("attendees") or []) if a.get("email") and a["email"].lower() != organizer_email.lower()][:100]
    if attendees:
        org = vCalAddress("mailto:" + organizer_email)
        if organizer_name:
            org.params["CN"] = vText(organizer_name)
        ev.add("organizer", org)
        for a in attendees:
            at = vCalAddress("mailto:" + a["email"])
            if a.get("name"):
                at.params["CN"] = vText(a["name"])
            at.params["ROLE"] = vText("REQ-PARTICIPANT")
            at.params["PARTSTAT"] = vText(a.get("status") or "NEEDS-ACTION")
            at.params["RSVP"] = vText("TRUE")
            ev.add("attendee", at, encode=0)
    if method_status:
        ev.add("status", method_status)
    return ev


def wrap(ev, method=None):
    cal = Calendar()
    cal.add("prodid", "-//%s//%s %s//EN" % (config.BRAND["org"], config.BRAND["app"], __version__))
    cal.add("version", "2.0")
    if method:
        cal.add("method", method)
    cal.add_component(ev)
    return cal


# ── VEVENT -> app event ─────────────────────────────────────────────

def event_json(ev, acct, coll, color, href=None, etag=None, occurrence=False):
    s, e = ev.get("dtstart"), ev.get("dtend")
    start = s.dt if s else None
    end = e.dt if e else None
    all_day = isinstance(start, dt.date) and not isinstance(start, dt.datetime)
    if end is None and start is not None:
        dur = ev.get("duration")
        end = start + (dur.dt if dur else (dt.timedelta(days=1) if all_day else dt.timedelta(0)))
    rrule = ev.get("rrule")
    repeat, until = "none", None
    if rrule:
        freq = (rrule.get("FREQ") or [""])[0]
        repeat = {v: k for k, v in REPEAT.items()}.get(freq, "custom")
        u = rrule.get("UNTIL")
        if u:
            until = (u[0].date() if isinstance(u[0], dt.datetime) else u[0]).isoformat()
    reminder = None
    for comp in ev.subcomponents:
        if comp.name == "VALARM" and comp.get("trigger") is not None:
            trig = comp.get("trigger").dt
            if isinstance(trig, dt.timedelta):
                reminder = int(-trig.total_seconds() // 60)
            break
    org = ev.get("organizer")
    atts = ev.get("attendee") or []
    if not isinstance(atts, list):
        atts = [atts]
    return {
        "uid": str(ev.get("uid") or ""), "acct": acct, "calendar": coll, "color": color, "href": href, "etag": etag,
        "title": str(ev.get("summary") or "(no title)"), "location": str(ev.get("location") or ""),
        "description": str(ev.get("description") or ""),
        "start": _iso(start) if start else None, "end": _iso(end) if end else None, "allDay": all_day,
        "repeat": repeat, "repeatUntil": until, "recurring": bool(rrule) or occurrence, "reminder": reminder,
        "sequence": int(ev.get("sequence") or 0), "status": str(ev.get("status") or ""),
        "organizer": {"email": _addr(org), "name": _cn(org)} if org else None,
        "attendees": [{"email": _addr(a), "name": _cn(a), "status": str(a.params.get("PARTSTAT", "NEEDS-ACTION"))} for a in atts],
    }


def expand(ics_text, start_utc, end_utc):
    """Occurrences of all events in an iCalendar object between start and end."""
    cal = Calendar.from_ical(ics_text)
    try:
        return recurring_ical_events.of(cal).between(start_utc, end_utc)
    except Exception:
        return [c for c in cal.walk("VEVENT")]


def master(ics_text):
    cal = Calendar.from_ical(ics_text)
    evs = [c for c in cal.walk("VEVENT") if c.get("recurrence-id") is None]
    return cal, (evs[0] if evs else None)


# ── invitations by email ────────────────────────────────────────────

def _site_tz():
    try:
        from zoneinfo import ZoneInfo
        from gencore_site import SITE
        return ZoneInfo(SITE["TIMEZONE"])
    except Exception:
        return dt.timezone.utc


def _when_text(ev):
    s = ev.get("dtstart").dt
    if isinstance(s, dt.datetime):
        local = s.astimezone(_site_tz())   # site TIMEZONE (/etc/gencore/site.conf), for the human-readable line only
        return local.strftime("%a %d %b %Y, %H:%M %Z")
    return s.strftime("%a %d %b %Y") + " (all day)"


def itip_message(from_email, from_name, to_list, cal, method, subject, text):
    """A mail that Outlook, Gmail and Apple Mail all understand as an invitation/response."""
    msg = EmailMessage()
    local, dom = from_email.rsplit("@", 1)
    msg["From"] = Address(display_name=from_name or "", username=local, domain=dom)
    msg["To"] = [Address(display_name=a.get("name") or "", addr_spec=a["email"]) for a in to_list]
    msg["Subject"] = subject
    msg["Date"] = email.utils.formatdate(localtime=True)
    msg["Message-ID"] = email.utils.make_msgid(domain=dom)
    msg["X-Mailer"] = config.BRAND["app"] + " " + __version__
    ics = cal.to_ical()
    msg.set_content(text)
    msg.add_alternative(ics, maintype="text", subtype="calendar", params={"method": method, "charset": "utf-8"}, cte="base64")
    msg.add_attachment(ics, maintype="application", subtype="ics", filename="invite.ics")
    return msg


def invite_text(ev, intro):
    lines = [intro, "", "When: " + _when_text(ev)]
    if ev.get("location"):
        lines.append("Where: " + str(ev.get("location")))
    org = ev.get("organizer")
    if org:
        lines.append("Organiser: " + (_cn(org) or _addr(org)))
    if ev.get("description"):
        lines += ["", str(ev.get("description"))]
    return "\n".join(lines)


def reply_vevent(ev, attendee_email, attendee_name, partstat):
    """The VEVENT an attendee sends back (METHOD:REPLY)."""
    r = Event()
    for key in ("uid", "sequence", "dtstart", "dtend", "summary", "organizer", "recurrence-id"):
        if ev.get(key) is not None:
            r.add(key, ev.get(key), encode=0)
    r.add("dtstamp", dt.datetime.now(UTC))
    at = vCalAddress("mailto:" + attendee_email)
    if attendee_name:
        at.params["CN"] = vText(attendee_name)
    at.params["PARTSTAT"] = vText(partstat)
    r.add("attendee", at, encode=0)
    return r


def set_partstat(ev, attendee_email, partstat):
    atts = ev.get("attendee") or []
    if not isinstance(atts, list):
        atts = [atts]
    changed = False
    for a in atts:
        if _addr(a).lower() == attendee_email.lower():
            a.params["PARTSTAT"] = vText(partstat)
            a.params.pop("RSVP", None)
            changed = True
    return changed


def parse_invite(msg, acct):
    """If a received message carries an invitation/response, describe it for the reading pane."""
    for part in msg.walk():
        if part.get_content_type() != "text/calendar" and part.get_content_type() != "application/ics":
            continue
        try:
            raw = part.get_payload(decode=True) or b""
            cal = Calendar.from_ical(raw)
        except Exception:
            continue
        method = str(cal.get("method") or "REQUEST").upper()
        ev = next((c for c in cal.walk("VEVENT")), None)
        if ev is None:
            continue
        info = event_json(ev, acct, None, None)
        me = next((a for a in info["attendees"] if a["email"].lower() == acct.lower()), None)
        info.update({"method": method, "myStatus": me["status"] if me else None,
                     "from": next((a for a in info["attendees"]), None) if method == "REPLY" else None})
        return info
    return None
