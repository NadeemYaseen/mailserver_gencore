<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# Admin guide

The admin panel is at `https://<host>/admin`. Only the networks listed under **Panel admins** can open it, and every
admin signs in with a password plus an authenticator app or a passkey. Everything an admin changes is written to the
**Audit Log**.

There are two kinds of admin (**Panel admins**):

- **Super admins** see every domain and the server-wide pages (spam filter, backups, policies and so on).
- **Domain admins** manage the mailboxes, aliases and lists of the domains given to them, and nothing else.

## First day

1. Finish the **setup wizard** (`./gencore setup` prints its link). It creates the first admin mailbox, the admin
   allow list, the DNS records and the certificate.
2. Open **Setup checklist** and make every line green: A/MX/SPF/DKIM/DMARC records, autoconfig, MTA-STS, reverse DNS
   (PTR, set by your hosting provider), the certificate and backups.
3. Add your domains (**All domains → Add domain**) and mailboxes (domain page → **New mailbox**, or **Migrations** to
   import a CSV or copy mailboxes from another server).
4. Under **Backups**, download the latest archive once and check it opens. Store `docker/backup.passphrase` away
   from the server: without it no backup can be read.
5. Under **Alerts**, enter who gets alerts, and consider an external heartbeat URL (the server cannot alert anyone if
   it is down).

## Overview and domains

**Dashboard**: mail volume, spam, top senders and recipients, disk and service health.

**Domain page** (one per domain in the menu): its mailboxes with quota use, plus tabs for aliases, the **Routing**
tab (alias domains such as `example.org` → `example.com`, catch-all, BCC copies) and DNS state. A domain admin sees
only these pages.

**Mailbox page** (click a mailbox):

| Tab | What you do there |
|---|---|
| Mailbox details | name, quota, active or not, password reset |
| Devices and networks | which apps connect from where; *Allowed networks* limits sign-in to, for example, the office |
| App passwords | see and revoke the user's per-device passwords |
| Server-side forwarding | forward a copy elsewhere (kept or not) |
| Filter scripts | the user's rules and automatic replies, read-only |
| Security check | 2FA, password age, recent failed sign-ins |
| Danger zone | delete: the mailbox is kept for 90 days, then purged unless a legal hold applies |

**Aliases**: extra addresses that deliver to one or more mailboxes.

**Mailing lists**: discussion lists and newsletters. Every member gets an own copy, signed with your DKIM key, with
a one-click unsubscribe link (as Gmail and Yahoo require) and, by default, the sender shown as "Name via List" so
DMARC passes everywhere; replies go to the author (or the whole list). Per list: who may post (members, anyone,
every post moderated, or moderators only), a subject prefix, joining by email (`list+subscribe@`, confirmed by a
link), the largest message and an archive. Posts that need approval wait under **Waiting**; moderators get an email
for each. Adding members can send each a confirmation first (double opt-in, needed for people outside the
organisation). After 5 bounces in 30 days a member is switched off.
**Shared mailboxes**: one mailbox several people open in their own mail apps (rights per person).
**Rooms & equipment**: bookable resources. Invite a room to a meeting and it accepts, or declines if it is already
booked; the panel shows each room's calendar.

## Mail flow

| Page | Use |
|---|---|
| **Mail Log** | search every message by sender, recipient, subject or ID; *details → Full trace* follows it through every service |
| **Allow & block lists** | senders or domains that always pass or are always refused (server-wide or per domain) |
| **Spam filter** | thresholds (tag → Junk, reject), impersonation protection (fake invoices, fake bosses), filter training |
| **Quarantine** | rejected spam and held messages, kept two weeks; release one to the recipient or delete it. Users see their own in webmail |
| **Queue** | mail waiting to go out; retry, hold or delete. A long queue usually means a remote server refuses you: check the Mail Log |

## Security

**Security Center**: banned IPs (unban, ban by hand), failed sign-ins, the attack map, TLS and DNS health.
**DMARC reports**: what other providers report about mail sent in your name. After two to four clean weeks, move
the DMARC policy from `p=none` to `quarantine`, then `reject`.
**DKIM keys**: the signing key per domain; *Rotate* makes a new key and shows the DNS record to publish (keep the
old record until the new one is live).

**Data protection** (DLP):

- **Rules**: look for patterns (card numbers, national IDs, medical record numbers, keywords) in mail going out and
  then monitor, tag, hold for approval or block. *Add the medical rule pack* creates six rules in monitor mode;
  watch **Incidents** for two weeks before switching any rule to block.
- **Waiting for approval**: held messages an approver releases or refuses.
- **Attachment policy**, **Disclaimer on mail sent outside**, **Tag on mail from outside**.
- **Retention policies**: delete mail older than N days per domain or mailbox. **Legal hold** stops every deletion
  for the chosen mailboxes, including the 90-day purge.
- **Test a message**: paste a message and see which rules match.

**Mail archive**: an unchangeable copy of every message sent or received (journaling), chained by hashes so a
removed or altered message is detected (*Verify*). Search, view and export for e-discovery. Switching it on needs
disk space: plan about the size of all mailboxes again.

**Alerts**: what to alert on (services down, disk, queue, blacklists, certificate expiry, brute force) and who gets
the mail. *Watchdog* can also restart a failed service automatically.

### Admin access

**Security → Admin access** (super admin) lists the addresses that may open the admin panel; everyone else gets
"403 Forbidden" (the webmail and mail apps are not affected). Add your current address with one click, remove an entry,
or edit the whole list (single IPs or networks such as `198.51.100.0/24`). Changes apply at once and are in the audit
log. A list that leaves out the address you are using is refused unless you confirm, so you do not lock yourself out by
accident. **Locked out anyway?** On the server, in the gencore-mail folder: `./gencore admin-allow add <your IP>`.

To see the DNS records each domain needs: Domains → a domain → DNS (checked live), or `./gencore dns` on the server.

### Directory sign-in (LDAP / Active Directory)

**Security → Directory sign-in** lets people sign in to mail (mail apps, GenCore Mail, phones) with their Windows or
LDAP password. Enter the server (`ldap://dc1.clinic.local`, STARTTLS recommended), a read-only service account, the
search base and, optionally, a group whose members get mail. **Test the connection** and **Preview a sync** change
nothing; **Save and switch on** tests first and only then switches on.

- GenCore never stores a directory password: Dovecot checks it by signing in to the directory as the person. Two-step
  sign-in in GenCore Mail and app passwords keep working.
- With *Sync every 15 minutes*, people whose email address is in one of your domains get a mailbox, names follow the
  directory, and the mailbox of someone who leaves is **switched off, never deleted** (switched on again if they
  return). A sync that would switch off more than half of the directory mailboxes stops and asks first; a directory
  that returns nobody switches nothing off.
- Mailboxes not in the directory (for example `postmaster@`) keep their own password. One mailbox can be moved either
  way on its page (Devices tab → Password source).
- Password changes happen in the directory: GenCore Mail says so instead of offering one, and the panel and API refuse
  to set a password on a directory mailbox.
- Active Directory: switched-off Windows accounts cannot sign in. OpenLDAP: the group option needs the memberOf overlay.

### Single sign-on (Microsoft, Google, Keycloak)

**Security → Single sign-on** adds a "Sign in with Microsoft" (or Google, Keycloak, any OpenID Connect provider)
button to GenCore Mail and, separately, to this panel. Register GenCore with the provider using the two redirect
addresses the page shows, then enter the issuer, client ID and client secret. **Save and check the provider** reads
its discovery document before anything is switched on.

- The address the provider returns must already be an active mailbox (GenCore Mail) or a panel administrator
  (panel). Nothing is created. For Microsoft, the sign-in name (`preferred_username`) is the email address.
- GenCore Mail gets no password from the provider; it makes a secret for that one sign-in, which is deleted when the
  person signs out or is signed out everywhere. The password sign-in keeps working, and mail apps on phones and
  computers keep using the mailbox password or an app password.
- Two-step sign-in: in GenCore Mail the provider's own two-step sign-in applies; the panel still asks for its
  authenticator code or passkey after the provider.

### Secure messages

**Security → Secure messages** is a portal for sensitive mail to people outside the organisation. When a message is
sent securely (the shield button in GenCore Mail's compose, or a Data protection rule in mode **Send securely**):

- recipients in your own domains get it as usual;
- every outside recipient gets an email with a personal link and **no content, not even the subject**;
- the link asks for a one-time code sent to that address, so a forwarded link is not enough; the recipient can then
  read the message, download attachments and reply (the reply comes back to the sender);
- each copy is stored encrypted with a key that exists only in that recipient's link, and deleted after the number
  of days you set (30 by default).

The page lists who opened what and lets you withdraw a message. GenCore Mail refuses to send a message marked
"Send securely" in plain text when the portal is not switched on.

### Email certificates (S/MIME)

Users add their own certificate in GenCore Mail (Settings → Email certificate) and can then sign and encrypt mail;
nothing needs switching on. The certificate file is stored in the webmail database; its password is encrypted with
a key in the webmail's data folder (`smime.key`), so a database copy alone cannot use it. Back up the data folder
with the database (the GenCore backup does).

## Administration

| Page | Use |
|---|---|
| **Audit Log** | every admin action, who and from where |
| **Logs** | live service logs (Postfix, Dovecot, Rspamd, webmail, panel) |
| **API & webhooks** | API keys for the REST API; webhooks that call your systems on events (see below) |
| **Weekly report** | the Monday summary email: volume, spam, top senders, problems |
| **Sending limits** | messages per hour per mailbox or domain, with live use; stops a stolen password from sending spam |
| **Policies** | password rules, MTA-STS for your domains, encrypted delivery (TLS required) to chosen domains, what users may change |
| **Migrations** | import mailboxes from another server over IMAP, or from a CSV |
| **Domain settings** | per-domain limits (mailboxes, quota) |
| **Panel admins** | admins, domain admins, allowed networks |
| **Backups** | nightly encrypted archives: download, test, make one now, restore; updates (*Update now*) |
| **Branding & notices** | logo, colour and organisation name for the panel and webmail; notices shown to users |
| **Setup checklist** | live DNS and certificate check |

## API & webhooks {#api-webhooks}

Create a key under **API & webhooks**. It is shown once; give it only the scopes it needs, and limit it to one
domain if it should not see the others. Calls go to `https://<host>/admin/api-v1.php?r=/v1/<resource>` with the
header `Authorization: Bearer <key>`, and only from the admin networks:

| Call | Scope |
|---|---|
| `GET /v1/domains` | `domains:read` |
| `GET /v1/mailboxes`, `GET /v1/mailboxes/<address>` | `mailboxes:read` |
| `POST /v1/mailboxes`, changes to `/v1/mailboxes/<address>` (name, quota, password, on/off) | `mailboxes:write` |
| `GET /v1/forwardings` | `forwardings:read` |
| `GET /v1/stats` (last 24 hours) | `stats:read` |
| `GET /v1/maillog` | `maillog:read` |
| `GET /v1/dlp/incidents` | `dlp:read` |

The full description is at `?r=/v1/openapi.json` (no key needed). Every change made through the API is in the Audit
Log as `api:<key name>`.

**Webhooks** receive the server's alert events (the same as the **Alerts** page) as a JSON POST
`{"id", "ts", "kind", "severity", "title", "body", "server"}`, signed in the header
`X-GenCore-Signature: sha256=<HMAC-SHA256 of the body with the webhook secret>`. Choose the kinds and minimum
severity per webhook; *Send test* checks your endpoint. A failed delivery is retried every minute, so the receiver
must accept the same `id` twice.

## Users' devices

Most mail apps (Outlook, Apple Mail, Thunderbird, phones) set themselves up from the email address alone through
autodiscover/autoconfig. iPhones and Macs can install a profile from webmail → Settings → Phones and other apps.
Manual settings: IMAP `<host>:993` SSL, SMTP `<host>:465` SSL (or 587 STARTTLS), user name = the full address.

If two-step sign-in is on, mail apps need an **app password** (webmail → Settings → App passwords), not the mailbox
password.
