# SPDX-License-Identifier: GPL-3.0-or-later
"""System notices from GenCore Mail to users (roadmap M-14): who they come from, the brand name, editable templates
and delivery straight into the inbox with `doveadm save` (no spam check, no bounce, never held).

Panel -> Branding & notices, all optional. emailpanel.branding (public values, the webmail reads them too):
  app_name       name shown in notices and the webmail (default "GenCore Mail")
  system_from    sender address of notices (default postmaster@<primary domain>)
emailpanel.settings:
  tpl_<name>_subject / tpl_<name>_body   template text; {placeholders} as listed in TEMPLATES
"""
import email.message
import email.utils
import os
import subprocess
import tempfile

from gencore_site import SITE, brand_names

DOCKER = os.path.exists("/run/gencore-project") and os.path.getsize("/run/gencore-project") > 0

# name -> (subject, body, placeholders)
TEMPLATES = {
    "quota": (
        "Your mailbox is {percent}% full",
        "Hello {name},\n\nyour mailbox {email} uses {used} of {quota} ({percent}%).\n\n"
        "When it is full, new mail is refused and senders get it back. Please delete mail you no longer need "
        "(and empty the Trash and Junk folders), or ask your administrator for more space.\n\n{brand}\n",
        ["name", "email", "percent", "used", "quota", "brand", "host"]),
    "quarantine": (
        "{count} message(s) held as spam",
        "The mail server refused these messages as spam and kept a copy for {days} days:\n\n{list}\n\n"
        "If one of them is mail you expected, open {brand} (https://{host}/app-next/), then Settings > Quarantine, "
        "and choose Deliver to inbox. Otherwise there is nothing to do: they are removed automatically.\n",
        ["count", "days", "list", "brand", "host"]),
    "dlp_held": (
        "Your message is waiting for approval",
        "Your message \"{subject}\" to {rcpts} matched the mail policy \"{rule}\", so it is waiting for an administrator to approve it before it is sent.\n\nYou will get another note when it is sent or refused. Nothing else is needed from you.\n\n{brand}\n",
        ["subject", "rcpts", "rule", "brand", "host"]),
    "dlp_released": (
        "Your message was approved and sent",
        "Your message \"{subject}\" to {rcpts} was approved by an administrator and has been sent.\n\n{brand}\n",
        ["subject", "rcpts", "rule", "brand", "host"]),
    "dlp_rejected": (
        "Your message was not sent",
        "Your message \"{subject}\" to {rcpts} was held by the mail policy \"{rule}\" and has not been sent. {reason}\n\nIf it has to go out, talk to your administrator.\n\n{brand}\n",
        ["subject", "rcpts", "rule", "reason", "brand", "host"]),
}


class _Keep(dict):
    def __missing__(self, k):
        return "{" + k + "}"


def settings(cur, *keys):
    if not keys:
        return {}
    cur.execute("SELECT k, v FROM settings WHERE k IN (%s)" % ",".join(["%s"] * len(keys)), keys)
    return dict(cur.fetchall())


def branding(cur):
    try:
        cur.execute("SELECT k, v FROM branding WHERE k IN ('app_name', 'org_name', 'system_from')")
        return dict(cur.fetchall())
    except Exception:  # noqa: BLE001  (migration 0008 not applied yet)
        return {}


def brand(cur):
    b = branding(cur)
    return brand_names(b.get("app_name") or "", b.get("org_name") or "")[0]


def sender(cur):
    addr = (branding(cur).get("system_from") or "").strip() or "postmaster@%s" % SITE["PRIMARY_DOMAIN"]
    return email.utils.formataddr((brand(cur), addr))


def render(cur, tpl, **values):
    """(subject, body) of template `tpl` with the values filled in; unknown {words} stay as they are."""
    subj, body, _ = TEMPLATES[tpl]
    s = settings(cur, "tpl_%s_subject" % tpl, "tpl_%s_body" % tpl)
    subj = (s.get("tpl_%s_subject" % tpl) or "").strip() or subj
    body = s.get("tpl_%s_body" % tpl) or body
    values.setdefault("brand", brand(cur))
    values.setdefault("host", SITE["HOSTNAME"])
    v = _Keep({k: str(x) for k, x in values.items()})
    return subj.format_map(v).replace("\n", " ")[:200], body.format_map(v)


def deliver(raw, rcpt):
    cmd = ["doveadm", "save", "-u", rcpt, "-m", "INBOX"]
    if DOCKER:
        cmd = ["gencore-in", "dovecot", *cmd]
    with tempfile.TemporaryFile() as f:
        f.write(raw)
        f.seek(0)
        r = subprocess.run(cmd, stdin=f, capture_output=True, timeout=120)
    if r.returncode:
        raise RuntimeError((r.stderr or r.stdout).decode(errors="replace").strip()[:300] or "doveadm save failed")


def send(cur, rcpt, tpl, **values):
    """Render template `tpl` and put it in rcpt's inbox."""
    subj, body = render(cur, tpl, **values)
    m = email.message.EmailMessage()
    m["From"] = sender(cur)
    m["To"] = rcpt
    m["Subject"] = subj
    m["Date"] = email.utils.formatdate(localtime=True)
    m["Message-ID"] = email.utils.make_msgid(domain=SITE["HOSTNAME"])
    m["Auto-Submitted"] = "auto-generated"
    m.set_content(body)
    deliver(m.as_bytes(), rcpt)
