<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# GenCore Mail

Self-hosted email for your organisation: mail, calendars, contacts and rooms, with webmail and an admin panel in
the browser. Your domain's name is shown to your users; everything runs on your own server.

## What you need
- A Linux server with a public IP address, 2 GB RAM (4 GB with virus scanning), 20 GB disk plus your mail.
- Docker Engine with the Compose plugin (`docker compose version` must work).
- Ports 25, 80, 443, 465, 587, 110, 143, 993, 995 open. Your provider must allow outgoing port 25.
- A server name such as `mail.yourdomain.org` whose DNS A record points to the server, and access to your DNS.

## Install
```sh
tar -xzf gencore-mail-*.tar.gz && cd gencore-mail-*/
sudo ./gencore install --domain yourdomain.org --email you@yourdomain.org
```
`--domain` is the part after @ in your addresses; the server is then `mail.yourdomain.org` (choose another with
`--hostname`). The installer builds the images on this server (10–20 minutes the first time), starts everything and prints a link to the **setup wizard** with a
one-time code. The wizard creates the first administrator, lists the DNS records to publish and gets the HTTPS
certificate.

**Keep a copy of `docker/backup.passphrase` somewhere else.** Backups cannot be opened without it.

## Everyday commands
| Command | What it does |
|---|---|
| `./gencore status` / `logs [service]` | what is running / what it is doing |
| `./gencore update` | run from a newly extracted release: takes over the running install, rebuilds, updates the databases; rolls back on its own if it does not start |
| `./gencore backup` / `restore FILE` | one encrypted backup file now / bring one back (also nightly: panel → Backups) |
| `./gencore dns` | the DNS records to publish for every mail domain |
| `./gencore setup` | the setup wizard link again |
| `./gencore set-domain DOMAIN` | fix the mail domain (before the first mailbox) or the server name |
| `./gencore admin-allow add 203.0.113.7` | let an address into the admin panel (when you are locked out) |
| `./gencore clamav on` | switch virus scanning on (on by itself at install with 3.5 GB RAM or more) |
| `./gencore uninstall` | remove everything (make a backup first) |

Updates can also be started from the admin panel: **Backups → Update now** (a backup is made first).

## Check the download
```sh
sha256sum -c gencore-mail-*.tar.gz.sha256
```

## Updating
```sh
./gencore backup
tar -xzf gencore-mail-NEW.tar.gz && cd gencore-mail-NEW       # anywhere
./gencore update
```
`update` finds the running install and takes over its settings (`docker/.env`), backup passphrase and backups, or
use `./gencore update --from /old/folder`. Delete the old folder once the update has worked.

## Guides
- [Installing](docs/INSTALL.md): every option, locked-out recovery, uninstalling, moving an older server
- [Admin guide](docs/guide/admin.md) · [Upgrades and backups](docs/guide/upgrade.md) · [Troubleshooting](docs/guide/troubleshooting.md)
- [User guide](docs/guide/user.md): webmail, phones and mail apps (also the **?** button inside the webmail)
- [Sizing a larger site](docs/SCALING.md)

## Licence
GPL-3.0-or-later; see [LICENSE](LICENSE).
