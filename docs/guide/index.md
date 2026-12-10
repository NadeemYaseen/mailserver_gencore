<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# GenCore Mail documentation

GenCore Mail is a self-hosted mail platform for a small or medium organisation: email, calendars, contacts and
rooms, with an admin panel and webmail in the browser. Underneath it runs Postfix, Dovecot, Rspamd and ClamAV.

| You are… | Start here |
|---|---|
| Installing a server | [Install](../INSTALL.md), then the setup wizard |
| Running the server | [Admin guide](admin.md) · [Upgrades and backups](upgrade.md) · [Troubleshooting](troubleshooting.md) |
| Using mail | [User guide](user.md) |
| Sizing a larger site | [Scaling](../SCALING.md) |
| Connecting other systems | [REST API and webhooks](admin.md#api-webhooks) · [Webmail API](../api/WEBMAIL-API.md) |
| Developing GenCore | [Architecture](../ARCHITECTURE.md) · [UI guide](../UI-GUIDE.md) · [Roadmap](../ROADMAP.md) |

## Addresses

With the host name `mail.example.com`:

| What | Where |
|---|---|
| Webmail | `https://mail.example.com/app-next/` (the older app: `/app/`) |
| Admin panel | `https://mail.example.com/admin` (only from the networks in *Panel admins → allowed networks*) |
| Calendars and contacts (CalDAV/CardDAV) | `https://mail.example.com/dav/` |
| Mail apps | IMAP 993, SMTP 465 or 587, POP3 995: the server is `mail.example.com`; most apps set themselves up from the address alone |

## Getting help

- The webmail has its own help page (the **?** button, top right).
- `./gencore logs [service]` on the server, and **Logs** in the panel, show what the services are doing.
- Report bugs in the project's issue tracker; never paste passwords, keys or backup passphrases into an issue.
