# GenCore Mail: architecture (as found on mail.azzmedical.info, 2026-12-08)

How the current system is built, where it came from, and how much of each part we can change.

---

## 1. The big picture

```
                         ┌───────────────────── one Debian 13 VM ─────────────────────────────────────┐
 Internet ──25──────────▶│ Postfix ──milter──▶ Rspamd ◀──▶ Redis        Rspamd ──▶ ClamAV (clamd)     │
                         │    │  (SQL lookups: domains, mailboxes, aliases, sender-login, BCC, relay)  │
                         │    └──LMTP──▶ Dovecot ──▶ /var/vmail (Maildir)   ◀── Sieve (global + user)  │
 Mail apps ──587/465────▶│ Postfix submission (SASL via Dovecot) ─▶ Rspamd (DKIM sign, rate limit)   │
 Mail apps ──993/995────▶│ Dovecot (IMAP/POP3; auth = MariaDB vmail)                                  │
                         │                                                                             │
 Browser ──443─▶ nginx ──┼─ /app/      → static PWA (compiled Preact)                                  │
                         ├─ /app/api/  → GenCore Mail API (FastAPI, uvicorn :8095) ─IMAP─▶ Dovecot     │
                         │                                    ├─SMTP 587─▶ Postfix                      │
                         │                                    └─CalDAV/CardDAV─▶ Radicale :5232         │
                         ├─ /admin     → Email Panel (PHP-FPM) ──sudo──▶ root helper scripts            │
                         └─ /dav/      → Radicale (auth = IMAP login to Dovecot)                        │
                         │                                                                             │
                         │ MariaDB: vmail · emailpanel · zcommail · iredapd · fail2ban · iredadmin      │
                         │ cron/timers: alerts, log indexer, DMARC import, rate-limit sync, usage,      │
                         │              weekly report, snoozer/shares, backup, certbot                  │
                         │ fail2ban + nftables (bans also written to the fail2ban DB for the panel)     │
                         └─────────────────────────────────────────────────────────────────────────────┘
```

There are three layers:

1. **Standard open-source daemons** do the actual mail work: Postfix, Dovecot, Rspamd, ClamAV, MariaDB, Redis, nginx, Radicale, fail2ban.
2. **An iRedMail-style data model** in MariaDB tells those daemons who exists (domains, mailboxes, aliases…).
3. **Custom GenCore software** sits on top: the admin panel, the webmail (API + app), and about ten helper scripts/services.

---

## 2. Where it came from (lineage)

The code and comments make the history clear:

- The installer ("ZCOM") originally ran **iRedMail** on their own server. iRedMail is an open-source installer that sets up Postfix + Dovecot + Amavis + SpamAssassin + iRedAPD + iRedAdmin + Roundcube, with a MariaDB schema called `vmail`.
- On that server they built two products of their own:
  - **Email Panel** (PHP): a richer admin UI used *alongside* iRedAdmin. Comments say "iRedMail global-admin", "iRedAdmin's own log", "Roundcube filters"; the `RC_DB_*` constants are for Roundcube.
  - **ZCOM Mail** (Python API + Preact app): a replacement for Roundcube. `scheduled.py` still mentions "iRedAPD and amavis".
- For this server they did **not install iRedMail**. Instead they rebuilt the same stack by hand and swapped parts:

| iRedMail part | On this server |
|---|---|
| `vmail` schema + Postfix/Dovecot SQL queries | **Kept** (the same tables and queries) |
| Amavis + SpamAssassin + ClamAV | **Replaced** by Rspamd (+ ClamAV via Rspamd), which is more modern |
| iRedAPD (policy daemon: throttling, greylisting) | **Not running.** Its DB `iredapd` is kept only as storage for the panel's Sending limits, and a cron script copies "unlimited" exemptions into Rspamd |
| iRedAdmin (admin UI) | **Not installed.** The `iredadmin` DB exists only so the Audit page can read an (empty) log |
| Roundcube | **Replaced** by ZCOM Mail, now "Gen Core Mail" |
| SOGo | Replaced by Radicale (calendar/contacts) |
| mlmmj (mailing lists) | Helper script and tables exist; **mlmmj itself is not installed** |

**What this means:** the core is solid and standard. However, the panel still carries features designed for iRedMail parts that aren't here. That is the main source of hidden bugs (see §6).

---

## 3. Components in detail

### 3.1 Mail transfer: Postfix 3.10
- Port 25 (inbound from the internet), 587 (submission, STARTTLS) and 465 (SMTPS), with authentication delegated to Dovecot (`private/dovecot-auth`).
- Every lookup comes from MariaDB through `config/postfix/mysql/*.cf`: domains, mailboxes, aliases, catch-all, domain aliases, sender-login (who may send as which address), per-user/domain BCC, sender-dependent relay hosts, transport (mailing lists).
- Milter → Rspamd (`127.0.0.1:11332`) for every message, inbound and outbound.
- Delivery → Dovecot over LMTP. Policy check → Dovecot quota-status on `:12340` (rejects mail for full mailboxes at SMTP time).
- Good hardening: `reject_sender_login_mismatch` (users can only send as their own addresses), TLS ≥ 1.2, `smtpd_forbid_bare_newline` (SMTP smuggling fix), VRFY off. IPv4 only.

### 3.2 Storage and access: Dovecot 2.4.1 + Pigeonhole
- IMAP, POP3, LMTP, ManageSieve (localhost only), quota-status.
- **Users come from SQL.** The passdb query checks `mailbox.active`, `domain.active`, a **per-protocol switch** (`enableimaptls`, `enablepop3`, `enablesmtp`…: the panel's "Access & services" tab) and **`allow_nets`** (the panel's "Allowed networks": a mailbox can be limited to office IPs).
- Mail is stored as Maildir under `/var/vmail/vmail1/<domain>/<a>/<b>/<c>/<user>-<timestamp>/Maildir` (the iRedMail path style); uid/gid 2000.
- Quota from `mailbox.quota` (MB). Usage is mirrored to `vmail.used_quota` via a dict (`quota_clone`).
- Shared folders/ACL via dict tables `share_folder` / `anyone_shares`; last-login times are written to `vmail.last_login`.
- Sieve:
  - a **global "before" script** moves mail marked `X-Spam: Yes` into Junk;
  - each user has a personal script, partly owned by the webmail (rules, auto-reply, blocked senders inside a marked block).
- `mail_log` plugin: deletes, moves and saves are logged (useful for "who deleted my mail?").

### 3.3 Filtering: Rspamd 3.12 + Redis + ClamAV 1.4
- Actions: greylist ≥ 4, add header (→ Junk) ≥ 6, reject ≥ 15. Viruses are rejected.
- **DKIM signing** for every domain that has a key in `/var/lib/rspamd/dkim/<domain>.dkim.key` (selector `dkim`). ARC is configured.
- **Rate limit:** 200 messages/hour per authenticated user, with an exemption list file generated from the DB.
- Controller/web UI on localhost only (not exposed).

### 3.4 Database: MariaDB 11.8

| DB | Owner | What it holds |
|---|---|---|
| `vmail` | Postfix, Dovecot, panel | `domain`, `mailbox` (incl. per-protocol switches, `allow_nets`, quota, maildir path), `alias`, `forwardings` (aliases **and** forwards; every mailbox has a self-row), `alias_domain`, `maillists`/`moderators`/`maillist_owners`, BCC tables, `sender_relayhost`, `admin`/`domain_admins`, `share_folder`/`anyone_shares`, **`zcom_shared_access`** (GenCore shared mailboxes), `used_quota`, `last_login`, `deleted_mailboxes` (90-day grace) |
| `emailpanel` | panel | `admin_2fa`, `admin_passkeys`, `audit_log`, `events` (alerts), `metrics` (health snapshots), `settings`, `login_attempts`, `last_ip`, `mb_usage` (daily storage), **log index** `mx_q`/`mx_r`/`mx_rej`/`lg` (parsed `mail.log`), `dmarc_*` |
| `zcommail` | webmail | `sessions` + `session_accounts` (encrypted credentials), `user_settings` (JSON per user), `login_attempts`, `push_subs`, `scheduled`, `snoozed`, `contacts` (legacy; contacts now live in Radicale) |
| `iredapd` | panel | `throttle` (Sending limits), `throttle_tracking` (unused) |
| `fail2ban` | fail2ban action `banned_db`, panel | `jails`, `banned` (ban history with reasons) |
| `iredadmin` | — | `log` (empty, legacy) |

DB users are separated by purpose: `vmail` (read-only, Postfix), `vmailadmin` (Dovecot + panel CRUD), `zcommail`, and `emailpanel_*` (alert, app, ext, f2b). This is good least-privilege design.

### 3.5 Admin panel: "Email Panel 2.0" (`panel/`, PHP 8.4, about 6.8k lines)
- **Two generations in one codebase:**
  - **v1 core:** `functions.php` (DB, auth, CSRF, SSHA512 password hashing, mailbox CRUD) and `sec-lib.php` (audit, TOTP, recovery codes, lockout). Older pages use `legacy.css`.
  - **v2:** `lib2.php` (index search, metrics, policies), `layout.php` (the Tabler shell) and the modern pages (dashboard, domain, mailbox, security center, maillog, queue…).
- **Auth:** password → TOTP or passkey (self-written WebAuthn in `webauthn-lib.php`) → forced enrolment + recovery codes. Roles: super admin (set on server) / admin (all domains) / domain admin (`domain_admins`).
- **Root actions go through `sudo`** (www-data → `/usr/local/sbin/email-panel-tool | -f2b | -mlmmj`). These cover log tracking, sign-in history, kicking sessions, queue operations, folder setup, offboarding, Sieve audit, and ban/unban. In Docker this becomes the `controller` service.
- **Data comes from pre-computed tables**, not live log parsing: `email-panel-indexer` (every 2 min) parses `mail.log` into `mx_*`/`lg`, and `email-panel-alerts` (every 2 min) writes `metrics`/`events` and sends alerts by email or Telegram. This makes pages fast.
- Unique features: Lockdown (one-click compromised-account response), Forwarding audit, DMARC viewer, Weekly report, Security Center with GeoIP (DB-IP Lite, monthly update), live Sending-limits view, CSV import, staff details and signature management.

### 3.6 Webmail: "Gen Core Mail" (`webmail/`)
- **Backend:** Python, FastAPI, about 4.7k lines, readable, with good comments. Runs as user `zcommail` on `127.0.0.1:8095`.
  - It is a **thin client of the mail server**: it speaks IMAP to Dovecot, SMTP-submission to Postfix and CalDAV/CardDAV to Radicale, always *as the user*. It keeps no copy of mail.
  - **Credential model:** the user's password is encrypted with AES-GCM using a key that lives only in their cookie. The DB holds only a hash of the session id plus ciphertext, so a DB dump reveals no passwords. CSRF: a required `X-ZM: 1` header plus SameSite=Strict cookies.
  - HTML mail is sanitised with `nh3` (allow-list); remote images are blocked until the user allows them.
  - Live updates via Server-Sent Events (IMAP IDLE on INBOX, plus a 30 s sweep of other folders).
  - Features: multiple accounts, conversations, snooze, scheduled send, drafts, rules/auto-reply/block (Sieve via ManageSieve), calendar with invitations (iTIP), contacts (CardDAV), company directory, shared mailboxes, folder brand icons (fetched server-side), web push.
- **Root side-services:**
  - `zcom-mail-push`: watches Maildir `new/` with inotify, then sends Web Push (VAPID keys in `/etc/zcom-mail`).
  - `zcom-mail-snoozer.timer`: every minute, wakes snoozed mail (via `doveadm exec imap`), sends scheduled mail, and applies shared-mailbox ACLs (`shares.py`).
- **Frontend:** a **compiled Preact + JSX app built with Vite** (one 213 KB JS file + one CSS file) and a PWA service worker (offline shell only; mail is never cached). **No source.** Small edits are possible (CSS variables, logo, manifest), but anything structural means a rebuild (roadmap v0.1b). The reference screenshots are in `docs/screens/`.

### 3.7 Calendar and contacts: Radicale 3.5
- Auth = IMAP login against Dovecot (with a 5-minute login cache). Rights = `owner_only`. Each user gets a default `calendar` and `contacts` collection.
- Used directly by phones/Thunderbird at `/dav/` (currently restricted to the admin IP list) and by the webmail backend on localhost.

### 3.8 Web front door: nginx 1.26 + certbot
- A single vhost: `/` → `/app/`, `/app/*` (public; login rate-limited to 10 req/min/IP), `/admin` (IP allow-list), `/dav/` (IP allow-list), `/help` and `/privacy` (currently 404).
- Strict CSP and security headers on the app; HSTS. One Let's Encrypt certificate for `mail.azzmedical.info`, with a deploy hook that reloads Postfix, Dovecot and nginx.

### 3.9 Protection and operations
- **nftables:** default-drop input, only the mail and web ports are open.
- **fail2ban:** jails for sshd, postfix, dovecot and webmail; every ban is also written to the `fail2ban` DB (custom action `banned_db`), so the panel can show history and reasons.
- **Backups:** nightly rsync hard-link snapshots + full `mysqldump`, keeping 7, on the same disk; a failure alert is mailed to postmaster.
- **Cron:**
  - every minute: rate-limit sync, snoozer/shares;
  - every 2 min: alerts and indexer;
  - hourly: usage, DMARC import;
  - Monday 09:00: weekly report;
  - monthly: GeoIP;
  - 02:30: backup.

---

## 4. Life of a message

**Inbound** (`someone@gmail.com` → `user@azzmedical.info`):
1. Postfix :25: HELO/sender/recipient checks. The recipient must exist in `vmail` (SQL), and quota-status says the mailbox is not full.
2. Milter → Rspamd: SPF, DKIM, DMARC, ARC, RBLs, Bayes, ClamAV. The action is accept, greylist, add header or reject.
3. Postfix → Dovecot LMTP → global Sieve (spam → Junk), then the user's Sieve (rules, auto-reply, blocks) → Maildir.
4. The push service sees a new file in `new/` and sends Web Push. The webmail's IDLE watcher shows it live.
5. The panel's indexer picks the delivery line out of `mail.log` within 2 minutes (Mail Log, dashboard charts).

**Outbound** (user sends from the webmail):
1. The webmail API builds the MIME message and submits it on 587 *as the user*. Postfix checks via SASL/Dovecot and sender-login maps.
2. Rspamd: rate limit (200/h), DKIM sign, scan.
3. Postfix delivers to the internet, using TLS when the other side offers it. Sent mail is saved to the Sent folder over IMAP.

---

## 5. How much can we change? (by part)

| Part | Source? | Freedom | Notes |
|---|---|---|---|
| Postfix, Dovecot, Rspamd, ClamAV, MariaDB, Redis, nginx, Radicale, fail2ban | Upstream open source | **Configure: 100 %.** Modify their code: never needed | We own the configs (`config/`). Upgrades come from Debian/upstream. |
| `vmail` schema (iRedMail-style) | SQL + queries in our configs | **High, but with care** | Postfix + Dovecot queries, panel and webmail all depend on it. Change it only via versioned migrations. Adding tables or columns is easy; renaming is expensive. Keep in mind it derives from GPL-3.0 iRedMail. |
| Admin panel (PHP) | **Full source** | **100 %** | Readable, commented. It mixes v1/v2 code; consolidate gradually. |
| Webmail API (Python) | **Full source** | **100 %** | Clean modules; the best spec for a new frontend. |
| Helper scripts and services | **Full source** | **100 %** | Become the `controller`/`cron` containers in Docker. |
| Webmail frontend (Preact build) | **No source** | **Low** | Re-skin via CSS variables and assets only. Real changes = rebuild from scratch (roadmap v0.1b), using `docs/screens/` + the API. |
| Vendored Tabler, ApexCharts | MIT | Use/modify freely | Keep the licence files. |

---

## 6. Known issues and weak points

1. ✅ *Fixed 2026-12-09:* sending limits (messages per hour/day, recipients per message, message size; mailbox > domain > global, -1 inherit, 0 unlimited) are enforced by the Rspamd plugin `gencore_limits` (`config/rspamd/lua.local.d/`). `gencore-ratelimit-sync` writes its map from `iredapd.throttle` and copies the Redis counters back to `throttle_tracking`. The built-in Rspamd `user_hourly` rule and `ratelimit_exempt.map` are gone.
2. **Leftover iRedMail features** exist in the UI or DB without a backend: mailing lists (mlmmj not installed), the iRedAdmin log, and Roundcube references in Forwarding audit.
3. **Hard-coded site values** in 18 files (domain, office IPs, WebAuthn host, report sender).
4. Root actions via sudo scripts: these need careful input validation (there is some) and are the main redesign point for Docker.
5. No tests and no frontend source (see the roadmap).
6. Ops issues on the live server (logrotate, freshclam timer, `/help` 404, PTR, off-site backup): see `/root/CLAUDE.md`.

---

## 7. Capacity (measured 2026-12-08, estimates beyond that)

**Today's VM:** 8 vCPU, 7.7 GB RAM, 92 GB disk. Resident memory: ClamAV about 1 GB, Rspamd about 850 MB, GNOME about 250 MB, MariaDB about 180 MB, webmail about 140 MB.

| Limit today | Value | Effect |
|---|---|---|
| Dovecot `default_process_limit` (imap `client_limit = 1`) | 500 | About 500 open IMAP connections in total. With phone + PC + webmail IDLE connections that is about **100–150 users online at once** |
| Disk | 92 GB, default quota 2 GB | About 40 mailboxes if everyone fills their quota; about 150–250 at a typical 300–500 MB per mailbox |
| Webmail | 1 uvicorn worker, in-memory IMAP pool + one watcher thread per open window | About 150–300 concurrent web users. More workers need sticky sessions or shared state (refactor) |
| Rspamd + ClamAV | 8 cores | About 20–50 messages/s scanned, which is far above clinic volumes |

| Stage | Mailboxes (rough) | Needs |
|---|---|---|
| Today, as configured | 150–250 | — |
| Same VM, tuned | 500–1,000 | Raise Dovecot limits, remove GNOME, grow the disk, keep ClamAV |
| Fully developed, single Docker server (16 vCPU, 32 GB, NVMe 2–4 TB) | 2,000–5,000 | Multi-worker webmail, FTS index, Argon2 hashing, monitoring |
| Larger / HA | 10,000+ | Scale-out design: Dovecot 2.4 CE has no director/replication, so use a proxy with per-user backend mapping in SQL, storage-level replication, a MariaDB cluster and several MX |

## 8. Security posture

**Good design already in place:**
- AES-GCM session-encrypted credentials in the webmail (a DB dump reveals no passwords)
- CSRF header + SameSite=Strict cookies; nh3 HTML sanitiser; remote images blocked; strict CSP
- separate least-privilege DB users
- admin TOTP + passkeys, admin IP allow list
- fail2ban with DB history; Postfix sender-login enforcement; TLS ≥ 1.2

**Weak points to fix:**
- Mailbox passwords use **SSHA512** (a fast hash). Move to ARGON2ID or BLF-CRYPT, re-hashing at each user's next login.
- `www-data` can run 3 root helper scripts via sudo. Their input validation hasn't been audited; they get replaced by the allow-listed controller.
- The WebAuthn (passkey) code is **self-written crypto**. Audit it or replace it with a maintained library.
- No user 2FA or app passwords yet, no quarantine, no tests, no security review of the custom code yet.
- Ops (see `/root/CLAUDE.md`): SSH password login on, installer key and networks still present, DB passwords known to the installer, GNOME on a server, no off-site backup.
