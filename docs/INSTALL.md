# Installing GenCore Mail (Docker)

## Requirements
- A Linux server with a public IP, 2 GB RAM (4 GB with virus scanning), 20 GB disk plus your mail.
- Docker Engine with the Compose plugin (`docker compose version`).
- Ports 25, 80, 443, 465, 587, 110, 143, 993, 995 free and open in the firewall. Outbound port 25 must be allowed by
  your provider.
- A host name (for example `mail.example.com`) whose A record points to the server, and access to the domain's DNS.

## Install
From the **release package** (`gencore-mail-X.Y.Z.tar.gz` on the project's Releases page; it pulls the published,
signed images, nothing is built on the server):
```sh
tar -xzf gencore-mail-X.Y.Z.tar.gz && cd gencore-mail-X.Y.Z
sudo ./gencore install --hostname mail.example.com --domain example.com --email you@example.com
```
From source instead (developers; builds the images on the server):
```sh
git clone <repository> gencore-mail && cd gencore-mail
./gencore install --hostname mail.example.com --domain example.com --email you@example.com
```
`--domain` is the mail domain, the part after @ in your addresses. Without it the installer asks, suggesting the host
name's domain (`mail.company.org` suggests `company.org`). It may differ from the host name: a server called
`mail.provider.com` can host `company.org`. Example names (`example.com`) are refused.

**Wrong domain?** Until the wizard has created the first mailbox, change it with
`./gencore set-domain company.org` (add `--hostname mail.company.org` to change the host name too). It restarts the
services; then reload the wizard. Later, add more domains in the admin panel (Domains → Add domain).

This checks the machine, writes `docker/.env` (random passwords) and `docker/backup.passphrase`, builds and starts the
stack, and prints a link to the **setup wizard** with a one-time code (`./gencore setup` prints it again). **Copy
`docker/backup.passphrase` somewhere safe:** backups cannot be opened without it.

The wizard (`https://mail.example.com/admin/setup.php`, reachable from anywhere until setup is finished):
1. **New server:** create the administrator mailbox; choose who may open the admin panel (your current address is
   offered); publish the DNS records it lists and watch them turn green (a Cloudflare API token can create the missing
   ones); get a Let's Encrypt certificate with one click once DNS points here. Postfix and Dovecot pick it up within
   the hour. At the first sign-in you link an authenticator app.
2. **Restore from a GenCore backup:** upload the archive (or copy it into `backups/` for large ones), enter its
   passphrase, check what it contains, type RESTORE.

Until DNS points at the server the certificate is self-signed (open the wizard by IP and accept the warning).
`ACME=yes` in `docker/.env` also switches Let's Encrypt on without the wizard.

- Webmail: `https://mail.example.com/app/` (new app: `/app-next/`)
- Admin panel: `https://mail.example.com/admin` (allowed networks: `ADMIN_ALLOW` in `docker/.env`)

### From published images with a git checkout

The release package does this for you. Released versions are published to `ghcr.io/<owner>/gencore/<service>` and
signed with cosign (keyless). With a checkout instead of the package, check out the release tag and point the
installer at the registry:

```sh
git checkout v0.2.0
GENCORE_IMAGE_PREFIX=ghcr.io/<owner>/gencore ./gencore install --hostname mail.example.com --email you@example.com
cosign verify ghcr.io/<owner>/gencore/web:0.2.0 \
  --certificate-identity-regexp 'https://github.com/<owner>/.*/release.yml@refs/tags/v.*' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

`./gencore update` after `git checkout <newer tag>` pulls that version's images (and rolls back if they do not start).
For a private repository, `docker login ghcr.io` first.

## Everyday commands
| Command | What it does |
|---|---|
| `./gencore status` / `logs [service]` | container states / follow logs |
| `./gencore update` | release package: downloads the newest release (`--version X.Y.Z` for a given one, `--package FILE` for a file you have), checks its SHA-256 and updates; git checkout: `git pull`, rebuild. Then database migrations and a health check; rolls back to the previous images if it fails |
| `./gencore enable-updates` | lets panel → Backups → **Update now** start an update (a host cron job, `/etc/cron.d/gencore-update`; `install` does this): backup, then `update`, outcome shown in the panel |
| `./gencore backup [--out DIR]` | one encrypted archive now (also made every night: panel → Backups, which also downloads and tests them) |
| `./gencore restore FILE` | replaces everything with the backup (checks the archive and passphrase first) |
| `./gencore dns` / `setup` | the DNS records / the setup wizard link |
| `./gencore set-domain DOMAIN [--hostname HOST]` | change the mail domain (before the first mailbox) or the server name |
| `./gencore clamav [on\|off\|status]` | virus scanning (ClamAV, about 1.5 GB more RAM). `install` switches it on with 3.5 GB RAM or more; choose with `--clamav yes\|no`. When off, the dashboard shows *Virus scanning · off* |
| `./gencore admin-allow [add\|remove NET... \| reset]` | who may open the admin panel; use it when you are locked out (below) |
| `./gencore uninstall [--keep-backups]` | remove everything, see below |

## Locked out of the admin panel

`/admin` only opens from the networks you chose in the setup wizard (or `ADMIN_ALLOW`). If your address changed or
you forgot to add it, on the server:

```sh
./gencore admin-allow                       # the list, and addresses refused at /admin in the last 3 days
./gencore admin-allow add 203.0.113.7       # add your address (find it at https://ifconfig.me) or a network
./gencore admin-allow remove 198.51.100.0/24
./gencore admin-allow reset                 # back to the private ranges only (10/8, 172.16/12, 192.168/16)
```
It applies at once (no restart), keeps `docker/.env` in step and records the change in the audit log. Removing the last
entry is refused, so the panel cannot be locked for everyone.

## Uninstall or start again

```sh
./gencore uninstall                  # asks you to type UNINSTALL; --yes skips the question
./gencore uninstall --keep-backups   # keep the backups folder
```
It removes GenCore's containers, data volumes (all mail, mailboxes, settings and keys), network and images, plus
`docker/.env`, `docker/backup.passphrase`, the update job and the backups folder. Each part is removed if it is found
and listed as "not found" if not, so it also cleans up a half-finished install; an image another container still uses
is kept and listed. **Make a backup first** (`./gencore backup`, then copy the file and the passphrase elsewhere) if
you may need anything. To start again: `./gencore install --domain yourdomain.org`.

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
