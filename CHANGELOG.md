# Changelog

All notable changes to GenCore Mail. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow SemVer (`0.x` until 1.0).
Release with `tools/release.sh <version>` (it reads the section for that version below).

## [Unreleased]

### Added
- New webmail (`webmail/next`) served for a staff pilot at `/app-next/` (W-08…W-10).
- Database baseline schema and migration runner `gencore-migrate` (D-06).
- Config renderer `gencore-render`; every config template uses named placeholders (D-03).
- Docker stack (`docker/`): images for every service on Debian 13 packages, compose file, and an end-to-end
  smoke test in CI (D-02, first cut).
- Controller (root actions + scheduled jobs) and guard (fail2ban with nftables bans) containers; logs shared in the
  same files and format as a single server (D-04).
- `./gencore install | update | backup | restore | dns`: encrypted portable backups, also from a bare-metal server;
  install guide `docs/INSTALL.md` (D-05, D-08b).
- Let's Encrypt in the web container (`ACME=yes`).
- Setup wizard (`/admin/setup.php`): first administrator, admin networks, live DNS checklist with optional Cloudflare
  record creation, Let's Encrypt, or "Restore from a GenCore backup" (D-07, D-08c).
- Backup page in the panel: nightly encrypted backups with retention, back up now, download, test, delete, failure
  alerts (D-08).

### Changed
- Scripts, panel and webmail read where the database, Sieve, CalDAV and the SMTP relay are from settings
  (defaults unchanged), in preparation for containers.
- Webmail brand defaults are GenCore's (they were the original vendor's).

### Fixed
- Webmail: editing or deleting a calendar event failed with "That event is not in your calendar" (Radicale's encoded links were compared with plain ones).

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
