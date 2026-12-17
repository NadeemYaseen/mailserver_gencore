# GenCore Mail

**Self-hosted email for organisations that need to keep their mail under their own control.**
Proven open-source mail software underneath (Postfix, Dovecot, Rspamd, ClamAV), with a modern webmail, a complete
admin panel and data-protection features built for regulated sectors such as healthcare. Everything is run from
the browser, and the whole server installs with one command.

![GenCore Mail webmail](docs/screens-next/desktop-light-02-inbox.png)

> **Status: pre-release (`0.2.0-dev`).** Every feature below is built and tested end to end in CI. Before 1.0 we
> still run an external penetration test, a load test with 2,000 mailboxes, and staff pilots.
> See the [roadmap](docs/ROADMAP.md).

---

## Why GenCore Mail

- **Your server, your data.** Mail, calendars, contacts and backups stay on hardware you choose. There is no cloud
  dependency, telemetry or licence server.
- **Easy to run.** One command installs it. A setup wizard in the browser covers the first administrator, DNS
  records with a live check, and the Let's Encrypt certificate. Updates are one click and roll back if anything
  fails. Encrypted backups run every night.
- **Built for sensitive mail.** Data-protection rules, a secure-message portal for outside recipients, S/MIME, a
  tamper-evident archive, retention policies and legal hold.
- **Standard parts, nothing locked in.** It speaks IMAP, POP3, SMTP, CalDAV and CardDAV, so any mail or calendar
  app works. Under the hood are plain Postfix, Dovecot and Rspamd configurations.

## Features

### Webmail
- A fast, installable app (PWA) for desktop and phone, in light and dark mode, in English, Urdu and Arabic
  (right-to-left included).
- Conversations, Focused / Other tabs, full-text search, snooze, scheduled send, undo send, keyboard shortcuts.
- Calendar (day, week, month, invitations, rooms and equipment) and contacts with a company directory.
- Push notifications, rules and automatic replies, signatures, shared mailboxes and send-as.
- Security: two-step sign-in, app passwords for phones and mail apps, a quarantine to review and release
  messages, sign-in with the organisation's directory or single sign-on.
- **Send securely:** outside recipients read sensitive mail on a protected page after a one-time code.
- **S/MIME:** sign and encrypt with your own certificate, and read signed and encrypted mail.

### Admin panel
- Domains, mailboxes, aliases, alias domains, catch-all, forwarding, quotas, sending limits and password policies.
- Mailing lists: members-only posting, moderation, double opt-in, one-click unsubscribe, DMARC-safe.
- Migrations from Gmail, Microsoft 365 or any IMAP server, with progress.
- DKIM key management with rotation, DNS checks, MTA-STS, DANE and per-domain TLS rules.
- Spam filter settings, allow and block lists, quarantine and the mail log with a full trace of every message.
- Security Center: failed sign-ins, blocked attackers, bans and an attack map.
- Two-step sign-in with authenticator apps or passkeys, a full audit log, and a REST API with scoped keys and
  webhooks.
- Backups (create, test, download, off-site copies), one-click updates, a watchdog with alerts, and log viewers for
  every service.

### Data protection and compliance
- **Data-protection rules (DLP):** card numbers, national IDs, IBANs, dictionaries and attachments. Each rule can
  monitor, block, hold the message for approval, or send it securely. Includes a "test a message" sandbox,
  incidents and reports.
- A medical rule pack (patient records, lab results, prescriptions, ICD-10 codes).
- Disclaimers and an "external sender" banner, an attachment policy, and lookalike-domain and CEO-fraud detection.
- A mail archive with a hash chain, search and export, plus retention policies and legal hold.
- Virus scanning (ClamAV) and Office-macro analysis.

### Identity and integration
- Directory sign-in (Active Directory / LDAP, with sync).
- Single sign-on with OpenID Connect (Microsoft Entra ID, Google, Keycloak).
- Automatic setup for Outlook, Thunderbird, iPhone and Android (autoconfig, autodiscover, `.mobileconfig`).

The full catalogue, with how it compares to other mail suites, is in [docs/FEATURES.md](docs/FEATURES.md).

## Quick start

You need a Linux server with a public IP address, Docker with the Compose plugin, 2 GB RAM (4 GB with virus
scanning) and a host name such as `mail.example.com` whose DNS you control.

```sh
git clone <repository-url> gencore-mail && cd gencore-mail
./gencore install --hostname mail.example.com --domain example.com --email you@example.com
```

Replace the example names with your own. `--domain` is the part after @ in your addresses; it may differ from the
host name's domain (for example `--hostname mail.provider.com --domain company.org`). The installer checks the machine, generates every password, builds and starts the stack, and prints a link to the
**setup wizard**. Open it, create the first administrator and publish the DNS records it shows. The certificate
follows once DNS points to the server.

**Keep a copy of `docker/backup.passphrase` somewhere safe.** Backups cannot be opened without it.

| | |
|---|---|
| Webmail | `https://mail.example.com/app-next/` |
| Admin panel | `https://mail.example.com/admin` |
| Mail apps | IMAP 993 · SMTP 587 / 465 · CalDAV / CardDAV `https://mail.example.com/dav/` |

Everyday commands:

```sh
./gencore status          # what is running
./gencore update          # update, with automatic rollback if it fails
./gencore backup          # an encrypted backup now (one is also made every night)
./gencore restore FILE    # restore a backup (also moves a non-Docker GenCore server onto Docker)
./gencore dns             # the DNS records this server needs
./gencore admin-allow add IP   # let an address open the admin panel (when locked out)
./gencore uninstall       # remove everything (containers, data, images) to start again
```

Read the [installation guide](docs/INSTALL.md) for published images, firewalls, virus scanning and moving servers.

## How it is built

```
                Internet: SMTP 25/465/587 · IMAP/POP3 · HTTPS 443
                                     │
     ┌──────────┬────────────────────┼──────────────────┬─────────────┐
  postfix ── rspamd + redis ── clamd (optional)        web (nginx, Let's Encrypt)
     │          │  spam, DKIM, DLP, limits            │       │           │
     └───────── dovecot (IMAP, LMTP, Sieve, search)   webmail  panel      dav
                     │                                 (FastAPI)(PHP)  (Radicale)
                  mariadb ───────────────────────────────────┴──────┘
     controller: the panel's root actions and scheduled jobs    guard: fail2ban bans
```

Each service is its own container, built from Debian 13 packages. The panel never gets root: privileged actions go
through a small controller with an allow-list. Settings, rules and lists live in the database and are synced to
Rspamd and Postfix maps within a minute. Read [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the details and
[docs/SCALING.md](docs/SCALING.md) for sizing (up to 5,000 mailboxes on one server).

## Documentation

| Guide | For |
|---|---|
| [User guide](docs/guide/user.md) | people using the webmail |
| [Administrator guide](docs/guide/admin.md) | running the server from the panel |
| [Installation](docs/INSTALL.md) · [Upgrades and backups](docs/guide/upgrade.md) · [Troubleshooting](docs/guide/troubleshooting.md) | operators |
| [Architecture](docs/ARCHITECTURE.md) · [Webmail API](docs/api/WEBMAIL-API.md) · [UI guide](docs/UI-GUIDE.md) | developers |
| [Roadmap](docs/ROADMAP.md) · [Tasks](docs/TASKS.md) · [Changelog](CHANGELOG.md) | where the project is going |

The guides are also built as a documentation site with MkDocs (`mkdocs.yml`).

## Repository layout

| Path | What |
|---|---|
| `panel/` | Admin panel: PHP 8.4, Tabler |
| `webmail/server/` | Webmail API: Python, FastAPI |
| `webmail/next/` | Webmail app: Preact + TypeScript + Vite |
| `docker/`, `gencore` | Container images, Compose stack and the `gencore` command |
| `config/` | Configuration templates for every service, database migrations, helper programs, Rspamd plugins |
| `tools/` | Tests, deploy, lint, leak check, release and screenshot tools |
| `docs/` | Guides, architecture, API, roadmap and screenshots |

## Development and tests

- `tools/docker-smoke.sh` builds the whole stack and tests it end to end. It covers install, the setup wizard, mail
  in and out, every panel and webmail feature, the spam and DLP rules, directory sign-in and SSO against real test
  servers, S/MIME, secure messages, and backup, wipe and restore. CI runs it on every change.
- Other CI workflows: code checks (`CI`), upgrades from earlier versions (`Upgrade`), virus scanning (`ClamAV`),
  the documentation site (`Docs`), a weekly load test (`Load`) and signed release images (`Release`).
- Before every commit: `tools/lint.sh` and `tools/leak-check.sh`. Secrets are never committed: configurations are
  stored as `*.example` templates with placeholders.
- Contributor rules (brand, UI, settings, audit log, migrations) are in [CLAUDE.md](CLAUDE.md) and
  [docs/UI-GUIDE.md](docs/UI-GUIDE.md).

## Security

Please report vulnerabilities privately to the maintainers, not in a public issue. The current internal review is
in [docs/SECURITY-REVIEW.md](docs/SECURITY-REVIEW.md); an external penetration test is planned before 1.0.

## Licence

GenCore Mail is free software under the [GNU General Public License v3.0](LICENSE) or later. It builds on Postfix,
Dovecot, Rspamd, ClamAV, MariaDB, nginx, Radicale and many other open-source projects, each under its own licence.
