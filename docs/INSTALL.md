# Installing GenCore Mail (Docker)

## Requirements
- A Linux server with a public IP, 2 GB RAM (4 GB with virus scanning), 20 GB disk plus your mail.
- Docker Engine with the Compose plugin (`docker compose version`).
- Ports 25, 80, 443, 465, 587, 110, 143, 993, 995 free and open in the firewall. Outbound port 25 must be allowed by
  your provider.
- A host name (for example `mail.example.com`) whose A record points to the server, and access to the domain's DNS.

## Install
```sh
git clone <repository> gencore-mail && cd gencore-mail
./gencore install --hostname mail.example.com --email you@example.com
```
This checks the machine, writes `docker/.env` (random passwords) and `docker/backup.passphrase`, builds and starts the
stack, and prints the DNS records to publish (MX, SPF, DKIM, DMARC, PTR). **Copy `docker/backup.passphrase` somewhere
safe:** backups cannot be opened without it.

Until DNS points at the server the certificate is self-signed. Then set `ACME=yes` in `docker/.env` and run
`./gencore up`: the web container gets a Let's Encrypt certificate and renews it; Postfix and Dovecot are reloaded
within the hour.

- Webmail: `https://mail.example.com/app/` (new app: `/app-next/`)
- Admin panel: `https://mail.example.com/admin` (allowed networks: `ADMIN_ALLOW` in `docker/.env`)

## Everyday commands
| Command | What it does |
|---|---|
| `./gencore status` / `logs [service]` | container states / follow logs |
| `./gencore update` | `git pull`, rebuild, database migrations, health check; rolls back to the previous images if it fails |
| `./gencore backup [--out DIR]` | one encrypted archive: databases, mail, DKIM keys, calendars and contacts, webmail data, push keys, certificates, settings |
| `./gencore restore FILE` | replaces everything with the backup (checks the archive and passphrase first) |
| `./gencore dns` | the DNS records again |

## Moving a bare-metal GenCore server to Docker
On the old server (as root, from a checkout of this repository): `./gencore backup --passphrase-file FILE`. It makes
the same archive from the host paths. On the new machine: install Docker, then
`./gencore restore gencore-backup-....tar.zst.gpg --passphrase-file FILE`. Host name and domains come from the backup;
new database passwords are generated. Switch DNS (or the IP) when the restore is done.

## What runs
| Service | Role |
|---|---|
| `postfix` | SMTP in (25) and submission (465, 587) |
| `dovecot` | IMAP/POP3, Sieve, LMTP delivery; also the web-push daemon and the one-minute task loop |
| `rspamd` + `redis` | spam filter, DKIM/ARC signing, sending limits |
| `clamd` | virus scanning (optional: `COMPOSE_PROFILES=clamav`, `CLAMAV=yes`) |
| `mariadb` | databases |
| `web` | nginx: webmail, admin panel, CalDAV/CardDAV, Let's Encrypt |
| `webmail`, `panel`, `dav` | webmail API, admin panel (PHP), Radicale |
| `controller` | the panel's root actions and the scheduled jobs; the only container with the Docker socket |
| `guard` | fail2ban on the host network: bans in an nftables prerouting chain |
| `init` | one-shot at every start: schema migrations, database users, first certificate, DKIM key |

Tested end to end in CI (`tools/docker-smoke.sh`): install, mail with login, open relay refused, delivery, IMAP, DKIM,
webmail and panel, CalDAV, controller, bans, backup, wipe and restore.
