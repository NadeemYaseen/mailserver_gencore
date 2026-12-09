#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Fill a demo mailbox with realistic sample content for UI screenshots.

Mail is written straight into the mailbox with `doveadm save` (no real delivery).
Contacts and calendar events go through the webmail API. Everything is fictional.
Usage (root): DEMO_USER=.. DEMO_PW=.. seed-demo.py [api_base]
"""
import datetime as dt, email.utils, json, os, subprocess, sys, urllib.request
from email.message import EmailMessage

U, PW = os.environ["DEMO_USER"], os.environ["DEMO_PW"]
API = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8095") + "/app/api"
DOM = U.split("@")[1]
now = dt.datetime.now(dt.timezone.utc)

def msg(frm, to, subject, body, ago_h, html=None, attach=None, msgid=None, reply_to_id=None):
    m = EmailMessage()
    m["From"], m["To"], m["Subject"] = frm, to, subject
    m["Date"] = email.utils.format_datetime(now - dt.timedelta(hours=ago_h))
    m["Message-ID"] = msgid or email.utils.make_msgid(domain="demo.example")
    if reply_to_id:
        m["In-Reply-To"] = m["References"] = reply_to_id
    m.set_content(body)
    if html:
        m.add_alternative(html, subtype="html")
    for name, ctype, data in attach or []:
        mt, st = ctype.split("/")
        m.add_attachment(data, maintype=mt, subtype=st, filename=name)
    return m.as_bytes()

def save(folder, raw):
    subprocess.run(["doveadm", "save", "-u", U, "-m", folder], input=raw, check=True)

me = f"Demo User <{U}>"
pdf = b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"
t1 = email.utils.make_msgid(domain="demo.example")
inbox = [
    ("Sara Malik <sara.malik@northwind-clinic.example>", "Weekly staff rota: week 51", "Hi all,\n\nThe rota for next week is attached. Please swap shifts through the front desk by Thursday.\n\nThanks,\nSara", 2, [("rota-week51.pdf", "application/pdf", pdf)]),
    ("Imran Qureshi <imran@contoso-labs.example>", "Lab results portal maintenance tonight", "Hello,\n\nThe results portal will be offline from 23:00 to 01:00 for maintenance. Results will queue and arrive afterwards.\n\nRegards,\nImran — Contoso Labs IT", 5, None),
    ("Accounts <billing@fabrikam-supplies.example>", "Invoice INV-20431 for December", "Dear customer,\n\nPlease find invoice INV-20431 attached. Payment is due within 30 days.\n\nFabrikam Supplies", 9, [("INV-20431.pdf", "application/pdf", pdf)]),
    ("Dr. Ayesha Khan <ayesha.khan@northwind-clinic.example>", "Re: New patient intake form", "Looks good to me. One change: put the allergy question before medications.\n\nAyesha", 20, None),
    ("IT Helpdesk <helpdesk@northwind-clinic.example>", "Your new mailbox is ready", "Welcome! Your mailbox is ready. Install the app on your phone from the browser menu (Install app / Add to Home Screen).", 30, None),
    ("Bilal Ahmed <bilal.ahmed@adventure-works.example>", "Meeting notes — equipment purchase", "Notes from today:\n- Two ultrasound units, quotes by Friday\n- Service contract 3 years\n- Training on site in January", 50, None),
    ("Newsletter <news@healthtech-weekly.example>", "This week in health tech: secure messaging, AI triage", "Top stories this week...", 70, None),
]
html_mail = msg("Front Desk <frontdesk@northwind-clinic.example>", me, "Holiday opening hours",
                "Holiday opening hours: 24–26 Dec closed; 27 Dec 9:00–13:00.", 1,
                html="<h2 style='color:#0b57d0'>Holiday opening hours</h2><table border=1 cellpadding=6 style='border-collapse:collapse'><tr><th>Date</th><th>Hours</th></tr><tr><td>24–26 Dec</td><td>Closed</td></tr><tr><td>27 Dec</td><td>9:00–13:00</td></tr></table><p>Have a good break!</p>")
save("INBOX", html_mail)
for i, (f, s, b, h, a) in enumerate(inbox):
    save("INBOX", msg(f, me, s, b, h, attach=a))
# a conversation thread
save("INBOX", msg("Dr. Ayesha Khan <ayesha.khan@northwind-clinic.example>", me, "Clinic workflow review", "Can we review the morning check-in workflow this week?", 40, msgid=t1))
save("Sent", msg(me, "Dr. Ayesha Khan <ayesha.khan@northwind-clinic.example>", "Re: Clinic workflow review", "Sure, Wednesday 11:00 works for me.", 39, reply_to_id=t1))
save("INBOX", msg("Dr. Ayesha Khan <ayesha.khan@northwind-clinic.example>", me, "Re: Clinic workflow review", "Perfect, I've sent an invite.", 38, reply_to_id=t1))
save("Sent", msg(me, "Sara Malik <sara.malik@northwind-clinic.example>", "Swap request: Tuesday morning", "Hi Sara, could I swap Tuesday morning with Wednesday afternoon?", 3))
save("Junk", msg("Prize Team <winner@lucky-draw.example>", me, "You have WON a free phone!!!", "Click here to claim.", 12))
# flags: first 3 unread stay unread; mark the rest read, star two
subprocess.run(["doveadm", "flags", "add", "-u", U, "\\Seen", "mailbox", "INBOX", "ALL"], check=True)
for subj in ("Holiday opening hours", "Weekly staff rota", "Lab results portal"):
    subprocess.run(["doveadm", "flags", "remove", "-u", U, "\\Seen", "mailbox", "INBOX", "HEADER", "Subject", subj], check=True)
for subj in ("Invoice INV-20431", "Meeting notes"):
    subprocess.run(["doveadm", "flags", "add", "-u", U, "\\Flagged", "mailbox", "INBOX", "HEADER", "Subject", subj], check=True)
subprocess.run(["doveadm", "flags", "add", "-u", U, "\\Seen", "mailbox", "Sent", "ALL"], check=True)

# --- contacts and calendar via the webmail API
def call(path, data=None, cookie=None, method=None):
    req = urllib.request.Request(API + path, data=json.dumps(data).encode() if data is not None else None, method=method,
                                 headers={"Content-Type": "application/json", "X-ZM": "1", **({"Cookie": cookie} if cookie else {})})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.headers.get("Set-Cookie"), json.loads(r.read() or b"null")
sc, _ = call("/login", {"email": U, "password": PW})
cookie = sc.split(";", 1)[0]
for c in [("Sara Malik", "sara.malik@northwind-clinic.example", "Northwind Clinic", "Practice Manager", "+92 300 0000001"),
          ("Dr. Ayesha Khan", "ayesha.khan@northwind-clinic.example", "Northwind Clinic", "Consultant", "+92 300 0000002"),
          ("Imran Qureshi", "imran@contoso-labs.example", "Contoso Labs", "IT Lead", ""),
          ("Bilal Ahmed", "bilal.ahmed@adventure-works.example", "Adventure Works", "Procurement", "+92 300 0000004")]:
    call("/contacts", dict(zip(["name", "email", "company", "title", "phone"], c)), cookie)
day = now.replace(hour=0, minute=0, second=0, microsecond=0)
def at(d, h, m=0): return (day + dt.timedelta(days=d, hours=h, minutes=m)).isoformat()
for ev in [{"title": "Clinic workflow review", "start": at(1, 6), "end": at(1, 7), "location": "Room 2", "description": "Morning check-in workflow"},
           {"title": "Staff meeting", "start": at(0, 9), "end": at(0, 10), "repeat": "weekly"},
           {"title": "Equipment vendor call", "start": at(2, 10), "end": at(2, 10, 30)},
           {"title": "Clinic closed — holiday", "start": (day + dt.timedelta(days=3)).date().isoformat(), "allDay": True}]:
    call("/calendar/event", {"acct": U, "event": ev, "notify": False}, cookie)
call("/logout", {}, cookie)
print("seeded: mail, contacts, events")

# Maildir INTERNALDATE = file mtime: back-date each file to its Date header, then rebuild this user's indexes.
import email.parser, glob, pathlib
home = subprocess.run(["doveadm", "user", "-f", "home", U], capture_output=True, text=True, check=True).stdout.strip()
for f in glob.glob(home + "/Maildir/**/cur/*", recursive=True) + glob.glob(home + "/Maildir/**/new/*", recursive=True):
    with open(f, "rb") as fh:
        d = email.parser.BytesHeaderParser().parse(fh).get("Date")
    if d:
        ts = email.utils.parsedate_to_datetime(d).timestamp(); os.utime(f, (ts, ts))
for f in glob.glob(home + "/Maildir/**/dovecot.index*", recursive=True) + glob.glob(home + "/Maildir/dovecot.list.index*"):
    pathlib.Path(f).unlink(missing_ok=True)
subprocess.run(["doveadm", "force-resync", "-u", U, "*"], check=True)
print("dates fixed")
