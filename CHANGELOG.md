# Changelog

All notable changes to GenCore Mail. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow SemVer (`0.x` until 1.0).
Release with `tools/release.sh <version>` (it reads the section for that version below).

## [Unreleased]
### Added
- Webmail compose: more fonts in the Font menu (Wide, Narrow, and 15 named fonts such as Arial, Calibri, Garamond,
  Tahoma, Times New Roman and Verdana), each with a similar fallback for readers who don't have it.

## [0.2.1] - 2026-12-18
One webmail for everyone, and a cleaner package.

**Install or update:** download `gencore-mail-0.2.1.tar.gz` below, check it with `sha256sum -c gencore-mail-0.2.1.tar.gz.sha256`,
extract it on the server and run `sudo ./gencore install` (new server) or `sudo ./gencore update` (it takes over the
settings, backup passphrase and backups of the running install).

### Changed
- One webmail, at `/app/`: the new GenCore Mail webmail (labels, search operators, rules, S/MIME and the rest) is now
  the only one. The previous compiled webmail is removed. Old `/app-next/` links and installed apps go to `/app/`, and
  open tabs of the previous webmail reload into the new one.
- Dashboard, top bar, report and alerts name what a service does (Webmail, Admin panel, Virus scanning...).
### Removed
- Backup scripts of the earlier non-Docker setup (`zmail-nightly-backup`, `gencore-offsite-backup`/`-restore`); the
  Docker install has its own backups (panel -> Backups).

## [0.2.0] - 2026-12-18
GenCore Mail on Docker, for customers: one package, a setup wizard in the browser, the customer's own name everywhere,
a new webmail and the mail, security and compliance features of a hosted suite.

**Install:** download `gencore-mail-0.2.0.tar.gz` below, then
`tar -xzf gencore-mail-0.2.0.tar.gz && cd gencore-mail-0.2.0 && sudo ./gencore install --domain yourdomain.org`
(the images are built on the server). Check it with `sha256sum -c gencore-mail-0.2.0.tar.gz.sha256`.

### Added
- **Docker stack** (one container per service) and the `gencore` command: install, set-domain, update (with
  automatic rollback), backup and restore (one encrypted file, also from an older bare-metal server), dns, setup,
  admin-allow (when locked out of the panel), clamav on|off (virus scanning; on by itself at install with 3.5 GB
  RAM or more, shown as *off* on the dashboard otherwise), uninstall (removes everything it finds and reports the rest).
- **Release tar** for customers: the program without the development files, with a SHA-256. Update: extract the
  new tar over the folder and run `./gencore update` (or panel → Backups → Update now).
- **Setup wizard**: first administrator, admin networks, live DNS checklist (optional Cloudflare record creation),
  Let's Encrypt, or restore from a backup. It uses the domain and server name given at install.
- **New webmail** (`/app-next/`): mail with conversations, compose, snooze, send later, Focused/Other, **labels**
  (Gmail-style, several per message), **search operators** (`from:` `to:` `subject:` `label:` `has:attachment` `is:`
  `before:` `after:`), rules that can add labels and **run on existing mail**, calendar, people, settings, app
  passwords, two-step sign-in, quarantine, S/MIME, live updates, web push, installable app, Urdu and Arabic.
- **Mail**: allow/block lists, password policy, app passwords, two-step sign-in for users, quarantine with digest,
  alias domains, catch-all, BCC copies, send as a group address, mailing lists, DKIM manager, spam learning and
  per-domain thresholds, Office macro scanning, mail client auto-setup, MTA-STS, TLS-RPT, DNSSEC resolver and DANE,
  mailbox migrations from Gmail, Microsoft 365 or IMAP, rooms and equipment, full-text search.
- **Security and compliance**: data protection (DLP) rules with incidents and hold for approval, disclaimers,
  attachment policy, retention policies and legal hold, mail archive with a hash chain, medical rule pack, secure-
  message portal, required encryption per recipient domain, look-alike domain and impersonation checks,
  directory sign-in (LDAP / Active Directory), single sign-on (OpenID Connect).
- **Admin panel**: branding, quota notices, watchdog with external heartbeat, message trace, log viewer, live mail
  flow, attack map, REST API with scoped keys and webhooks, command palette, Admin access page, off-site backups
  (SFTP / S3), admin and user guides.

### Changed
- The customer's domain is the name users and admins see (panel, webmail, sign-in pages, notices, app icons, 2FA);
  "GenCore" appears only on super-admin screens.
- Webmail logo and app icons are a neutral envelope until the customer sets a logo in Branding.
- Several webmail workers; no Dovecot auth cache; sizing guide for 2,000–5,000 mailboxes.

### Fixed
- Dashboard: service health works in Docker, and a switched-off optional service is not shown as down.
- Mail Log index reads RFC 3339 syslog stamps (the Mail Log and charts were empty).
- Webmail: editing or deleting a calendar event failed with "That event is not in your calendar".

## [0.1.0] - 2026-12-09
Foundation release: the code is in git, deployable, reviewed, and its promises are true.

### Added
- One settings file for site values: `/etc/gencore/site.conf` (all keys optional).
- Sending limits are enforced: Rspamd plugin `gencore_limits` applies the panel's per-mailbox, per-domain and default limits (messages per hour/day, recipients per message, message size); live usage shows in the panel.
- Encrypted off-site backup (`gencore-offsite-backup`) to a private GitHub release, with `gencore-offsite-restore`.
- `gencore-purge-deleted`: mail of deleted mailboxes is really removed after the 90-day keep period.
- CalDAV/CardDAV usable from outside the office, protected by fail2ban jail `gencore-dav` and a rate limit.
- New help and privacy pages (`/help`, `/privacy`).
- CI: lint (PHP, Python, shell) and secret scanning on every push.

### Changed
- Product name shown as "GenCore" / "GenCore Mail" / "GenCore Admin".
- Mailing-list screens hidden until mailing lists ship (v0.5).
- Dovecot limits raised for about 2,000 concurrent connections.

### Fixed
- Panel fail2ban whitelist editor wrote to a missing file and could not remove single IPs.
- Bulk password reset now signs users out of GenCore Mail.
- Blacklist and reputation checks used a wrong server IP; installer networks were trusted by alerts.
- Daily logrotate failure for Dovecot logs.

### Removed
- Roundcube and iRedAdmin leftovers; the hard-coded 200/hour Rspamd rule.

### Security
- The admin panel no longer uses sudo: root actions go through `gencore-controller` (signed, single-use, allow-listed requests).
- Mailbox and admin passwords are stored as Argon2id; older SSHA512 hashes are upgraded at the next sign-in.
- Installer SSH key and networks removed, SSH key-only, all database passwords rotated.
