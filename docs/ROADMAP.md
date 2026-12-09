# GenCore Mail: roadmap

Updated **2026-12-08** after the full server tour, architecture study, mailcow comparison, capacity and security review.
Sources: [ARCHITECTURE.md](ARCHITECTURE.md) (how it works today) · [FEATURES.md](FEATURES.md) (what to build and why) · [UI-GUIDE.md](UI-GUIDE.md) (look and feel) · [screens/](screens/) (webmail reference) · the task list is [TASKS.md](TASKS.md).

## Principles
- **GUI first:** every feature ships with its panel (admin) or webmail (user) screen. Without a GUI it is not done.
- **Same look, more wow:** reuse the panel's Tabler shell and the webmail tokens; add polish, never a new design language.
- **Engines stay standard:** Postfix, Dovecot, Rspamd, ClamAV, MariaDB, Redis, nginx and Radicale are configured, never forked. Our code is the panel, webmail, controller and glue.
- **Docker is the product.** mail.azzmedical.info is the **dev server** (live, used for testing). When the Docker build is ready, its bare-metal setup is removed and it is re-installed with the Docker installer. Docker installs are also verified on a separate clean machine.
- **Security gates every release:** no release with open high findings; secrets never in git; every admin action audited.
- Release only from tags, with a CHANGELOG, an upgrade path from the previous release and a tested restore. SemVer `0.x` until 1.0.

## Where we start (baseline, 2026-12-08)
- **Mailcow parity:** of 59 worthwhile features, 18 done (31 %), 15 partial (25 %), 26 missing (44 %). Five of the done ones are GenCore-only.
- **Capacity:** about 150–250 mailboxes, about 100–150 users online at once (Dovecot process limit 500, disk 92 GB).
- **Security:** good webmail design; weak spots are SSHA512 hashes, sudo helpers, self-written WebAuthn, no user 2FA, open hand-over items.
- **Known bugs:** sending limits only partly enforced; logrotate failing; `/help` and `/privacy` 404; `/dav` office-only.
- **Webmail frontend:** compiled Preact bundle with no source, so it gets rebuilt from the API + 78 reference screenshots.

## Timeline at a glance
Target dates assume about 2 developers (or 1 developer + Claude). Total effort is about 40–55 developer-weeks.

| Release | Theme | Target | Parity after | Capacity target |
|---|---|---|---|---|
| **Phase 0** | Secure and stabilise the live server | Dec 2026 (1–2 wk) | 31 % | 500+ mailboxes |
| **v0.1** | Foundation: own the code, fix core bugs, security review | Jan 2027 (3–4 wk) | 35 % | — |
| **v0.1b** | New webmail frontend (parallel) | Jan–Feb 2027 (5–7 wk) | — | — |
| **v0.2** | Docker + browser setup wizard + update/backup | Feb–Mar 2027 (5–6 wk) | 40 % | 1,000 |
| **v0.3** | Mailcow parity essentials | Apr–May 2027 (7–8 wk) | 80 % | — |
| **v0.4** | DLP and compliance (medical differentiator) | Jun–Jul 2027 (7–8 wk) | 80 % + extras | — |
| **v0.5** | Identity and integrations | Aug–Sep 2027 (5–6 wk) | 95 % | — |
| **v0.6** | Scale and polish | Oct 2027 (4–5 wk) | 100 % of planned | 2,000–5,000 |
| **v1.0** | GA: pentest, load test, docs, licence | Nov 2027 | — | proven 2,000+ |

---

## Phase 0: "Secure the live server" (Dec 2026)
Goal: close the hand-over, fix what is broken, and buy capacity on the existing VM. These are operations, not product work.
- Hand-over checklist: installer SSH key and networks removed, SSH keys-only, all DB passwords rotated, postmaster password changed.
- **PTR record** (ISP), off-site encrypted backup, first nightly backup verified.
- Fix logrotate, the freshclam timer and `/help` + `/privacy`; decide `/dav` exposure.
- Quick capacity wins: raise Dovecot process limits, remove GNOME (about 250 MB RAM), plan a disk increase.
- **Exit:** `systemctl --failed` empty, PTR resolves, an off-site backup restored once, checklist closed.

## v0.1 "Foundation" (Jan 2027)
Goal: the code is ours, reproducible, safe to change, and its core promises are true.
- Repo + redacted configs ✅ (2026-12-08). Remote on GitHub, branch protection, CI (lint, static analysis, secret scan).
- **One settings source:** remove hard-coded site values (18 files: domain, office IPs, WebAuthn host, report sender).
- **Fix sending limits:** generate Rspamd ratelimit rules from the DB (per user and domain, recipients, size). Retire the iRedAPD leftovers.
- **Security review** of panel, helpers and webmail API; fix highs/mediums. Replace or audit the self-written WebAuthn.
- **Password hashing → ARGON2ID** (re-hash on login).
- **Controller service** replaces the 3 sudo helpers (fixed allow-list, HMAC). Prerequisite for Docker.
- Clean up iRedMail/Roundcube leftovers in the UI (mailing-list page without mlmmj, iRedAdmin log, Roundcube wording).
- Rename internal `zcom-mail`/`zcommail`/`Email Panel` → `gencore-*` (code and services; DB names at the v0.2 migration).
- **Exit:** CI green, no open high findings, limits enforced as shown in the panel, zero hard-coded site values.

## v0.1b "New webmail frontend" (Jan–Feb 2027, parallel)
- Spec = the FastAPI API (about 50 endpoints) + `docs/screens/` (78 shots) + webmail tokens (UI-GUIDE §2).
- Written from scratch (Vite + TypeScript; Preact or React), with GenCore's own accent, icons and logo; no Google look-alikes.
- Runs side by side: `/app` (old) and `/app-next` (new) until feature parity, then swap.
- Fixes on the way: dark mode follows the OS by default; HTML mail readable in dark mode; accessibility (keyboard, screen reader).
- **Exit:** every reference screen reproduced (desktop + mobile, light + dark), staff pilot of 1 week, old bundle retired.

## v0.2 "Docker + easy install" (Feb–Mar 2027)
Goal: a working server in 10 minutes, **finished in the browser**.

| Container | Contents | Notes |
|---|---|---|
| `postfix` | Postfix 3.10 + SQL maps | 25/465/587 |
| `dovecot` | Dovecot 2.4 + Pigeonhole + quota-status | 993/995/143/110; mail volume |
| `rspamd` + `redis` | Rspamd 3.12 | DKIM volume; UI internal only |
| `clamd` | ClamAV | optional for small RAM |
| `mariadb` | MariaDB 11.8 | volume + healthcheck |
| `web` | nginx + ACME | certificates for `mail.`, `autodiscover.`, `autoconfig.`, `mta-sts.` per domain |
| `panel` | PHP-FPM 8.4 | talks to `controller`, no Docker socket |
| `webmail` | FastAPI + push + snoozer | |
| `dav` | Radicale | |
| `controller` | allow-listed root/service actions | the only container with the Docker socket |
| `guard` | fail2ban-equivalent, nftables | host network, NET_ADMIN |
| ~~`cron`~~ | merged into `controller` (decided 2026-12-10): the jobs need the same service access; plain cron | |

- `./gencore install` asks only for the hostname and admin email, checks ports/RAM/DNS, generates secrets and starts the stack.
- **Setup wizard** (sign-in page style): admin + 2FA → domain → **live DNS checklist** (A, MX, SPF, DKIM, DMARC, PTR, MTA-STS, autodiscover; optional Cloudflare auto-create) → certificate → test mail.
- `./gencore update` (migrations + rollback on failed health check) with an **Update button** in the panel; `./gencore backup|restore` with restic targets (S3/SFTP/NAS) and a backup page in the panel.
- **Backup and restore (decided 2026-12-08):**
  - `gencore backup` makes one consistent **portable archive**: a `.tar.zst` with mail, DBs, DKIM keys, configs and a manifest, **encrypted** with the owner's passphrase/key.
  - The user decides where it goes: download it from the panel, or send it with a chosen destination (local/USB/NAS path, SFTP, S3-compatible, SMB, Google Drive/OneDrive via rclone).
  - Optional nightly **incremental** mode (restic, deduplicated, encrypted) for large servers.
  - `gencore restore <file>` on the command line, or **"Restore from backup"** as the first choice in the setup wizard.
  - Retention, a test-restore button and alert on failure in the panel.
- **Convert the dev server:** take a final backup archive of the bare-metal install, remove it, run `./gencore install` with "Restore from backup" (this also proves the restore path).
- **Exit:** a clean machine gets to a working mail server through the wizard in ≤ 15 minutes; the dev server runs on Docker, restored from its own archive.

## v0.3 "Mailcow parity essentials" (Apr–May 2027)
- **Mail flow ›** Quarantine (release, delete, allow sender; per-domain policy; user digest with one-click release).
- **Security ›** Allow/block lists (global/domain/user), spam thresholds per domain/user, TLS policy + MTA-STS/DANE status, password policy, forwarding hosts.
- **Domains ›** domain aliases, catch-all, send-as & delegates, DKIM manager (generate/rotate/live DNS check), BCC/journal.
- **Administration ›** Migrations (imapsync: Gmail, Microsoft 365 OAuth2, IMAP), Branding (logo, colour, name), quota notifications, mailbox templates, system announcement.
- **Webmail Settings:** two-step sign-in, app passwords, my spam lists, my quarantine, "bring my old mailbox".
- **Platform:** Unbound, Olefy, MTA-STS + TLS-RPT, autodiscover/autoconfig/iOS profile, spam learning from Junk/Not junk, watchdog, `/dav` public behind the guard.
- **Exit:** about 80 % parity; a mailbox can be migrated from Gmail/365 by an admin without CLI.

## v0.4 "DLP & compliance" (Jun–Jul 2027)
- **DLP engine:** an Rspamd Lua plugin on outbound mail. Rules go GUI → DB → map files (controller sync).
  - Detectors: card + Luhn, CNIC, IBAN, passport, phone, bulk addresses, custom regex, weighted medical dictionaries (patient, diagnosis, lab result, MRN), attachment type by magic bytes, encrypted archives, recipient conditions.
  - Actions: log · warning banner · **hold for approval** · reject with an explanation · copy to compliance · notify manager.
  - Monitor-only mode.
- **GUI:** Security › Data protection: rules (Enforcing/Monitor/Off), rule editor, **"Test a message" sandbox** with highlighted matches, incidents, approvals queue, reports.
- **Compliance pack:** domain disclaimers, external-sender banner, attachment policy, journaling/archive (hash-chained, search, export), retention + legal hold, audit export, signed compliance report.
- **Exit:** a pilot at azzmedical in monitor mode for 2 weeks, then enforcing; false-positive rate tracked.

## v0.5 "Identity & integrations" (Aug–Sep 2027)
LDAP/AD and OIDC (Entra ID, Google, Keycloak) for webmail and panel; REST API with scoped keys + OpenAPI page; webhooks; resources (rooms); per-user TLS enforcement.

**Mailing lists (decided 2026-12-08): mlmmj + our GUI.** It is fast (C, no daemon), proven (iRedMail's default), and its tables, transport and helper already exist. It is managed only from the panel/webmail and must meet today's industry rules:
- RFC 2369 List-* headers and **RFC 8058 one-click unsubscribe** (required by Gmail/Yahoo for bulk senders since 2024)
- **DMARC-safe** From rewriting ("Name via List") for senders whose domain has `p=quarantine/reject`, plus DKIM signing of list mail
- double opt-in subscribe; default posting = members only; optional moderation queue in the panel
- per-list rate limit, size limit and attachment policy; DLP applies to list mail
- archive (members-only, optional); bounce processing that auto-disables dead addresses

## v0.6 "Scale & polish" (Oct 2027)
Multi-worker webmail (shared session state); full-text search (Flatcurve); message trace; lookalike/BEC detection; S/MIME + secure-message portal; log viewers for every service; i18n (English, Urdu, Arabic RTL); performance tuning for 2,000–5,000 mailboxes.

## v1.0 GA (Nov 2027)
External pentest + fixes; load test at 2,000 mailboxes / 500 concurrent webmail users; docs site; upgrade test matrix 0.2→1.0; backup/restore drill; licence finalised; public release.

## Later (not scheduled)
Multi-server/HA design (Dovecot proxy with per-user backend mapping, replicated storage, MariaDB cluster, second MX) for 10,000+ mailboxes; ActiveSync (only if customers demand it).

---

## Cross-cutting tracks
- **Wow track** (UI-GUIDE §3), one or two per release: v0.2 setup wizard · v0.3 command palette + skeletons · v0.4 live mail-flow ribbon + DLP sandbox · v0.5 attack map · v0.6 view transitions + brand theming.
- **Security track:** every release runs a secret scan, dependency audit and review of new root/controller actions. v1.0 adds an external pentest.
- **Docs track:** admin guide and user guide grow with each feature; screenshots are refreshed by `tools/capture-webmail.py`.

## Legal (before any public release)
- Custom code ownership was taken over at hand-over (owner's statement 2026-12-08); keep the signed document on file.
- **Licence: GPL-3.0** (decided 2026-12-08, `LICENSE` in the repo). It is compatible with the iRedMail-derived schema and the vendored MIT parts. Anyone who receives GenCore gets the source; running it as a hosted service does not require publishing changes (that would be AGPL).
- Vendored Tabler and ApexCharts (MIT): keep licence files. The new webmail must not reuse code from the compiled bundle.
