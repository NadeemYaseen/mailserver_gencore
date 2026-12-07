# GenCore Mail: roadmap

Planned 2026-12-08. Feature selection and priorities come from [FEATURES.md](FEATURES.md); look and feel rules are in [UI-GUIDE.md](UI-GUIDE.md).

**Principles**
- **GUI first:** every feature ships with its panel (admin) or webmail (user) screen. A feature without a GUI is not done.
- **Same look, more wow:** see UI-GUIDE.
- **Docker is the product; the current VM is customer #1.** azzmedical.info migrates to the Docker build at v0.2.
- Release only from tags. Each release has a CHANGELOG entry, an upgrade path from the previous release, and a tested restore.
- Versioning: SemVer `0.x` until 1.0. Images: `ghcr.io/<org>/gencore-<service>:<version>`.

---

## v0.1 "Foundation" (2–3 weeks)

Goal: the code is owned, reproducible and safe to change.

- [x] Git repo, code imported, configs as redacted `.example` templates (2026-12-08)
- [x] ~~Get webmail frontend source~~: **not obtainable (decided 2026-12-08)**. Rebuild the webmail frontend as new GenCore code (see v0.1b)
- [ ] Keep the signed handover/ownership papers with the repo owner (see *Legal*)
- [ ] Remove hard-coded site values (18 files mention `azzmedical.info`, office IPs in `lib2.php` `OFFICE_NETS`, `WA_HOSTS`, `RPT_FROM`…) and move them into one settings source (DB `settings` table + env)
- [ ] Rename internal `zcom-mail`/`zcommail`/`Email Panel` → `gencore-*` in code (keep DB names until the migration in v0.2)
- [ ] Replace the panel's **sudo helpers** (`email-panel-tool`, `-f2b`, `-mlmmj`…) with one **controller API** (see architecture). This is a prerequisite for Docker.
- [ ] CI (GitHub Actions): `php -l`, PHPStan level 3, `ruff` + `pytest` (webmail), shellcheck, secret scan (gitleaks), image builds
- [ ] Fix known live issues: logrotate file, freshclam timer, `/help` & `/privacy` 404, `/dav` exposure decision
- [ ] Security review of the custom code (panel incl. self-written WebAuthn, sudo helpers, webmail API); fix findings
- [ ] Password hashing SSHA512 → ARGON2ID (re-hash on login); raise Dovecot process limits (capacity, ARCHITECTURE §7)
- [ ] `CHANGELOG.md`, `VERSION`, branch rules: `main` protected, PRs only

## v0.1b "New webmail frontend" (parallel to v0.1, 4–6 weeks)
- Spec = the **FastAPI backend** (`webmail/server/zcommail/main.py`: every endpoint the UI uses) + screenshots/recordings of every screen of the current build + the design tokens in UI-GUIDE §2.
- Written from scratch (Vite + React/TypeScript or similar). Do not copy code out of the minified bundle; rebuild the behaviour and our own look.
- Use the same API, so the backend stays unchanged and both frontends can run side by side (`/app` old, `/app-next` new) until parity.

## v0.2 "Docker + easy install" (4–6 weeks)

Goal: `curl … | sh` or `git clone && ./gencore install` → working server in 10 minutes, **finished in the browser**.

### Containers (Debian trixie-slim base, same versions as today)
| Service | Contents | Notes |
|---|---|---|
| `postfix` | Postfix 3.10 + MySQL maps | ports 25/465/587 |
| `dovecot` | Dovecot 2.4 + Pigeonhole + quota-status | 993/995/143/110; `/var/vmail` volume |
| `rspamd` | Rspamd 3.12 | DKIM keys volume; controller only on the internal network |
| `redis` | Redis | |
| `clamd` | ClamAV + freshclam | optional (`GENCORE_CLAMAV=0` for small RAM) |
| `olefy` | Office macro scan | v0.3 |
| `mariadb` | MariaDB 11.8 | volume, healthcheck |
| `unbound` | DNSSEC resolver for Postfix/Rspamd | v0.3 |
| `web` | nginx + ACME client (lego or certbot) | 80/443; certificates for every domain's `mail.`, `autodiscover.`, `autoconfig.`, `mta-sts.` |
| `panel` | PHP-FPM 8.4 admin panel | no docker socket, talks to `controller` |
| `webmail` | FastAPI webmail + push + snoozer | |
| `dav` | Radicale | |
| `controller` | small Python service: restart a service, queue ops, ban/unban, run backup, apply config, read logs | **the only container with the Docker socket**, with a fixed allow-list of actions and an HMAC token |
| `guard` | fail2ban-equivalent: reads auth events, bans via nftables | `network_mode: host`, `cap_add: NET_ADMIN` |
| `cron` | supercronic: alerts, indexer, ratelimit sync, reports, usage, backups | |

### Install experience
1. `./gencore install` asks only the **hostname** and **admin email**, checks ports 25/80/443, RAM and DNS, writes `.env` and generates all secrets (nothing is ever shown to the user or committed), then runs `docker compose up -d`.
2. It prints one URL: `https://<host>/setup` with a one-time token.
3. The **setup wizard** in the browser (sign-in page style) has these steps: admin password + 2FA → first domain → **DNS checklist with live green ticks** (A, MX, SPF, DKIM, DMARC, PTR, MTA-STS, autodiscover), with copy buttons and optional Cloudflare API auto-create → certificate issued → send a test mail → done.
4. `./gencore update` pulls and migrates the DB (idempotent migrations), with automatic rollback on a failed health check. The panel shows "Update available" with a changelog and an update button (via the controller).
5. `./gencore backup|restore` uses the same snapshot format as today, plus restic targets (S3, SFTP, NAS).

### Migration of the live VM
- Export `vmail`, `emailpanel`, `zcommail`, `fail2ban` and `iredapd` (throttle tables), plus Maildirs, DKIM keys and Radicale collections, then import into volumes. Dry-run on a clone VM first. Cut over within a short maintenance window (same IP, so no DNS change).

## v0.3 "Mailcow parity: essentials" (6–8 weeks)

Admin panel (new sidebar items stay in the existing groups):
- **Mail flow ›** Quarantine (list, preview, release, delete, allow sender; per-domain policy; daily digest email to users with one-click release)
- **Security ›** Allow & block lists (global/domain/user), Spam settings (thresholds per domain), TLS policy (outbound per destination; MTA-STS/DANE status), Password policy
- **Domains ›** a domain gets the tabs *Domain aliases*, *Catch-all*, *Send-as & delegates*, *DKIM* (generate, rotate, show the DNS record with live check), *Autodiscover*
- **Administration ›** Migrations (imapsync jobs with progress bars; presets for Gmail, Microsoft 365 with OAuth2, and generic IMAP), Forwarding hosts, Branding (logo, primary colour, name, login text)
- Mailbox › Quota notifications, App passwords (admin view)

Webmail **Settings**: two-step sign-in, App passwords, Spam (my allow/block list, my quarantine), Migrate my old mailbox.

Platform: Unbound, Olefy, MTA-STS + TLS-RPT hosting, autodiscover/autoconfig/iOS `.mobileconfig`, spam learning (imapsieve → `rspamc learn_*`), watchdog service with alerts, `/dav` public behind the guard.

## v0.4 "DLP & compliance" (6–8 weeks), the medical differentiator

### DLP engine design
- **Where:** a Rspamd Lua plugin `gencore_dlp` running on **outbound** (authenticated) and optionally internal mail.
- **Rules from GUI → DB → map files** synced by the controller every minute, the same pattern as today's ratelimit sync.
- **Detectors:** built-in patterns with validation (credit card + Luhn, Pakistan CNIC `#####-#######-#`, IBAN with checksum, passport, phone, email lists > N), custom regex, keyword dictionaries with weights (e.g. "diagnosis", "lab result", "patient", MRN format), attachment detectors (file type by magic bytes, encrypted ZIP/PDF, password-protected Office, size), and recipient conditions (external only, domain list, count).
- **Actions:** allow + log · add warning banner · **hold for approval** (quarantine with an approver group) · reject with a friendly bounce explaining why · redirect a copy to the compliance mailbox · require encryption (v0.6) · notify the sender's manager.
- **Scope:** per domain, group or mailbox; *monitor-only* mode to tune rules before enforcing.
- **GUI:** Security › **Data protection**, with a rule list (pills: Enforcing / Monitor / Off), a rule editor (when → detect → do), a **"Test a message" sandbox** (paste text or upload `.eml`, see which rules fire with highlighted matches), incidents (timeline, who, what matched, decision), approvals queue (approve/deny with comment, audited), and a reports tab (incidents per week, top rules, top senders).

### Compliance pack
- Domain **disclaimers/footers** (HTML + text, inbound/outbound, internal skip), **external-sender banner**
- **Attachment policy** (block lists by type; quarantine executables and macros)
- **Journaling/archive:** BCC journal to an archive store (separate volume, WORM-like with hash chain), search, export to `.mbox`/`.eml` ZIP
- **Retention policies** (per folder/domain) + **legal hold**
- Audit log export (CSV/JSON), signed weekly compliance report

## v0.5 "Identity & integrations"
LDAP/AD and OIDC (Entra ID, Google, Keycloak) for webmail + panel; REST API with scoped keys + OpenAPI page; webhooks (new mailbox, DLP incident, ban); real mailing lists (mlmmj: subscribe, moderation, archive); resources (rooms) via Radicale scheduling; mailbox/domain templates; system announcement mail.

## v0.6 "Scale & polish"
Multi-worker webmail (shared session state); Full-text search (Dovecot FTS Flatcurve); message trace view; lookalike-domain/BEC detection; per-user TLS enforcement; S/MIME + secure-message portal (DLP "require encryption"); log viewers for every service; multi-language UI (English, Urdu, Arabic: RTL-ready in Tabler).

## v1.0 GA
External security review/pentest, load test (500 mailboxes), docs site, upgrade test matrix 0.2→1.0, backup/restore drill, licence finalised, public release.

---

## Cross-cutting: the "wow" track (every release)
Ship 1–2 items from UI-GUIDE §3 per release: v0.2 setup wizard · v0.3 command palette + skeletons · v0.4 live mail-flow ribbon + DLP sandbox highlighting · v0.5 attack map · v0.6 view transitions + brand theming.

## Legal (before any public release)
- Ownership of the custom code was taken over at handover (owner's statement 2026-12-08). Keep the signed handover/assignment document on file; it is what proves the right to relicense and distribute.
- Third-party parts keep their own licences regardless of ownership (see below).
- The SQL schema and Postfix/Dovecot queries are derived from iRedMail (GPL-3.0). Decide the GenCore licence accordingly (AGPL-3.0 or GPL-3.0 is the simplest compliant choice), or rewrite the schema.
- Vendored: Tabler (MIT), ApexCharts 3.54.1 (MIT). Keep `LICENSE` files and pin versions.
