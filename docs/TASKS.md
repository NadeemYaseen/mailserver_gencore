# GenCore Mail: task list

Updated 2026-12-08. Phases and goals are in [ROADMAP.md](ROADMAP.md). Tick a box when done, and add the date and commit or PR.

**Who:** **You** = owner/admin (needs your accounts, decisions or physical access) · **Dev** = development (Claude or a developer) · **Ops** = a change on the live server (Dev does it after your go-ahead).
**Size:** S ≤ ½ day · M 1–3 days · L 1–2 weeks · XL > 2 weeks.

## Done
- [x] Server tour, `/root/CLAUDE.md` (2026-12-08)
- [x] Admin access for 139.47.39.134 (2026-12-08)
- [x] Git repo `gencore-mail`, code + redacted configs (a945278)
- [x] Mailcow feature catalogue + gap analysis (`FEATURES.md`)
- [x] Architecture, capacity and security docs (`ARCHITECTURE.md`)
- [x] Demo mailbox + seeder; 78 webmail reference screenshots (337bcf3)

---

## Phase 0: Secure the live server (Dec 2026)
| ID | Task | Who | Size | Notes |
|---|---|---|---|---|
| P0-01 | ~~Git remote~~ ✅ `NadeemYaseen/mailserver_gencore` | You | S | done 2026-12-08 |
| P0-02 | ~~Remove the installer SSH key~~ ✅ | Ops | S | done 2026-12-09 |
| P0-03 | ~~SSH keys-only~~ ✅ `sshd_config.d/10-gencore-keys-only.conf` | Ops | S | done 2026-12-09; user `mnrnauman` has no key yet |
| P0-04 | ~~Remove installer networks~~ ✅ allow list, fail2ban, and hard-coded in panel/helpers (alerts trusted them; blacklist checks used the installer's IP) | Ops | S | done 2026-12-09 |
| P0-05 | ~~Rotate all DB passwords~~ ✅ 8 users, each tested (2026-12-09). **postmaster@ password still the installer's: you change it in webmail** | Ops + You | M | |
| P0-06 | Ask the ISP for PTR 163.61.136.162 → mail.azzmedical.info | You | S | Biggest deliverability risk |
| P0-07 | ~~Verify the first nightly backup~~ ✅ 3 snapshots ok (12-07, 12-08, 12-09) | Ops | S | done 2026-12-09; failure alert path not yet tested |
| P0-08 | ~~Off-site encrypted backup~~ ✅ GPG AES-256 archive → private GitHub release `offsite-backups`, daily 04:15, keep 7; test restore identical | Ops | M | done 2026-12-09; **you must keep a copy of the passphrase off the server** |
| P0-09 | ~~Fix logrotate~~ ✅ | Ops | S | done 2026-12-09 |
| P0-10 | ~~Disable `clamav-freshclam-once.timer`~~ ✅ `systemctl --failed` empty | Ops | S | done 2026-12-09 |
| P0-11 | ~~`/help` + `/privacy`~~ ✅ new GenCore pages (the old ones were another company's ZMail pages) | Ops | S | done 2026-12-09; check the privacy wording |
| P0-12 | ~~Open `/dav`~~ ✅ jail `gencore-dav` + nginx limit `gencore_dav` | Ops | S | done 2026-12-09 |
| P0-13 | ~~Dovecot limits~~ ✅ process 2000, client 10240 | Ops | S | done 2026-12-09 |
| P0-14 | ~~Remove GNOME~~ ✅ 191 packages purged, `sudo`/NetworkManager pinned | Ops | S | done 2026-12-09; a reboot frees more |
| P0-15 | Plan a disk increase (92 GB is the mailbox limit) | You | S | Hypervisor |
| P0-16 | Delete the installer tarballs in `/root` (about 52 MB) once stable | Ops | S | |
| P0-17 | File the signed hand-over / ownership document | You | S | Legal |

## v0.1: Foundation (Jan 2027)
| ID | Task | Who | Size | Depends |
|---|---|---|---|---|
| F-01 | GitHub: branch protection, PR template, CODEOWNERS | You | S | P0-01 |
| F-02 | ~~CI~~ ✅ `.github/workflows/ci.yml`: `tools/lint.sh` (php -l, ruff errors, shellcheck errors, redaction/config guards) + gitleaks; `tools/leak-check.sh` for local commits | Dev | M | done 2026-12-09; PHPStan to add with a baseline in F-06 |
| F-03 | ~~Settings source~~ ✅ `/etc/gencore/site.conf` (KEY=value: HOSTNAME, PRIMARY_DOMAIN, ADMIN_EMAIL, PUBLIC_IPS, OFFICE_NETS, TIMEZONE; all optional with host defaults) read by `panel/site.php`, `gencore_site.py`, shell `site()`; no site values left in code | Dev | L | done 2026-12-09; becomes `.env` in Docker |
| F-04 | ~~**Sending limits enforced**~~ ✅ Rspamd plugin `gencore_limits` + `gencore-ratelimit-sync` (map + usage); tested rcpts/size/rate on demo | Dev | M | done 2026-12-09 |
| F-05 | ~~Retire iRedAPD leftovers~~ ✅ throttle tables → `emailpanel`, `iredapd` + `iredadmin` dropped (`config/sql/2026-12-09-f05-*.sql`) | Dev | M | done 2026-12-09 |
| F-06 | ~~Security review~~ ✅ `docs/SECURITY-REVIEW.md` | Dev | L | done 2026-12-09 |
| F-07 | ~~Fix review findings (high/medium)~~ ✅ all fixed; open items scheduled (F-09, F-10, F-03) | Dev | L | done 2026-12-09 |
| F-08 | ~~WebAuthn audit~~ ✅ sound, kept (see SECURITY-REVIEW) | Dev | M | done 2026-12-09 |
| F-09 | ~~Password hashing → ARGON2ID~~ ✅ panel + webmail write `{ARGON2ID}` (19 MiB, t=2); old hashes upgraded at next panel/webmail sign-in; webmail sees only the scheme via view `vmail.mailbox_pw_scheme` (`config/sql/`) | Dev | M | done 2026-12-09; IMAP-only users upgrade when they next use webmail or change password |
| F-10 | ~~Controller service~~ ✅ `gencore-controller` (Unix socket, HMAC + timestamp + nonce, helper/sub-command allow-list), panel client `controller-lib.php`, sudo rule removed; tested forged/replayed/expired/unlisted requests | Dev | L | done 2026-12-09 |
| F-11 | ~~Hide the mailing-list UI~~ ✅ `FEATURE_MAILLISTS` (off) hides menu, domain card and page | Dev | S | done 2026-12-09 |
| F-12 | ~~iRedAdmin/Roundcube leftovers~~ ✅ RC code, iRedAdmin log source, jail label removed. Found: bulk password reset did not end webmail sessions (fixed); nothing purged deleted mailboxes' mail (new `gencore-purge-deleted`, daily) | Dev | S | done 2026-12-09 |
| F-13 | Rename internals `zcom-mail`/`zcommail` → `gencore-*` | Dev | M | **Moved into D-02/D-03 (decision 2026-12-09):** renaming live paths, units, the system user, jail and cookie on this VM would be redone by the Docker build; the images use `gencore-*` names from the start |
| F-14 | ~~"Gen Core" → "GenCore"~~ ✅ code, live brand settings; panel shows "GenCore Admin" | Dev | S | done 2026-12-09 |
| F-15 | ~~CHANGELOG, VERSION, release script~~ ✅ `tools/release.sh <ver>` (tag + GitHub release from the changelog section) | Dev | S | done 2026-12-09 |
| F-16 | ~~Deploy-from-repo script~~ ✅ `tools/deploy-live.sh` (`--check` drift, `--apply` backup+validate+reload, `--pull`) | Dev | M | done 2026-12-09; code only, configs stay `*.example` until F-03 |
| F-17 | ~~Licence + SPDX headers~~ ✅ GPL-3.0; SPDX on 69 source files (live copies synced) | Dev | S | done 2026-12-09 |

## v0.1b: New webmail frontend (Jan–Feb 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| W-01 | ~~API contract~~ ✅ `docs/api/webmail-openapi.json` + `WEBMAIL-API.md` (46 paths / 50 operations) from `tools/export-openapi.py`; response bodies are untyped in the code, so W-03+ also record real responses | Dev | S |
| W-02 | ~~Project scaffold~~ ✅ `webmail/next` (Preact + TS + Vite, base `/app-next/`), GenCore tokens (accent #0054a6, same token names), own logo + icon set, sign-in, shell (top bar, rail, folders), theme follows OS; CI builds it | Dev | M |
| W-03 | Mail: list, conversation, reader (safe HTML), compose/editor, attachments, drafts | Dev | XL | *In progress:* list, reader, **compose** (chips + suggestions from recent/contacts/directory, rich editor, inline pictures, uploads with progress, autosave drafts, open drafts, reply/reply all/forward with quote and attachments, send-as, high importance, send later, 5 s undo, attachment reminder) done; remaining: none for W-03 |
| W-04 | ~~Snooze, schedule, search, Focused/Other, bulk actions, shortcuts~~ ✅ snooze presets + Snoozed folder + unsnooze, Scheduled view (send now / cancel and edit), search across folders, Focused/Other, selection toolbar, shortcuts (c / j k o u r a f e # s x, g i/s/d, ? help) | Dev | L |
| W-05 | ~~Calendar~~ ✅ day/week/month, mini month, calendars on/off, overlap layout, now line, event details, new/edit/delete with repeat, reminder, location, invitations; invitation card in the reader (yes/maybe/no, cancel, replies). Found and fixed a server bug: event edit/delete always failed | Dev | L |
| W-06 | ~~People~~ ✅ contacts (search, details, add/edit/delete, send email) and company directory (add to contacts) | Dev | M |
| W-07 | ~~Settings~~ ✅ dialog with 9 sections: accounts (names, add/remove, change password), signatures, writing (undo send, warnings), automatic replies, rules (server-side, order, on/off), junk (block list), appearance, notifications (web push), phones & apps; shared mailboxes as folders, multi-account in nav/menu | Dev | L |
| W-08 | ~~PWA, push, mobile, dark mode, a11y~~ ✅ manifest + own icons (`tools/make-webmail-icons.py`), service worker (push, badge, offline shell), live updates over `/events` (new mail in ~1.5 s) with chime, unread count in title/badge, mobile layout, theme follows OS, axe-core audit clean on 7 screens × light/dark | Dev | M |
| W-09 | ~~Visual parity check~~ ✅ `tools/capture-webmail-next.py` → `docs/screens-next/` (80 shots, same names); all 78 reference screens reproduced, differences listed in `docs/screens-next/README.md`; gaps found and built: row “More actions” (block sender, create rule), junk/trash banner, in-app help | Dev | M |
| W-10 | `/app-next` side-by-side rollout, 1-week staff pilot, swap — 🟡 **live at `/app-next/` since 2026-12-09** (nginx block in `config/nginx/templates/zcom-mail.tmpl`, deploy `tools/deploy-live.sh --webmail-next`, smoke test with real CSP clean). Left: staff pilot (1 week), then swap `/app/` to the new build | You + Ops | M |

## v0.2: Docker + easy install (Feb–Mar 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| D-01 | Docker on a separate clean machine for install tests (you); dev server converts at D-11 | You | S |
| D-02 | Images: postfix, dovecot, rspamd, redis, clamd, mariadb, web(ACME), panel, webmail, dav | Dev | XL | 🟡 `docker/` (one multi-stage Dockerfile on Debian 13 packages, `compose.yml`); Let's Encrypt in `web` (`ACME=yes`) + hourly Postfix/Dovecot reload; CI smoke test passes end to end. Left: clamd profile in CI, `gencore-*` names inside (F-13), published images (D-09) |
| D-03 | ~~Config templating from `.env`~~ ✅ `gencore-render` + named placeholders (round-trip identical to live), `render-defaults.server.env` / `docker/defaults.env`, DB users template, every service endpoint configurable; entrypoints render at start | Dev | L |
| D-04 | ~~`controller`, `guard`, `cron`~~ ✅ controller (helpers unchanged via `docker exec` stand-ins; **cron merged in**, its jobs need the same access), guard (fail2ban, host network, nftables prerouting bans, `gencore-banned-db`), rsyslog writes the same log files on a shared volume; all checked in CI | Dev | L |
| D-05 | ~~`./gencore install | update | backup | restore` CLI~~ ✅ `./gencore` (+ `up/down/status/logs/dns`); install checks Docker/RAM/ports, generates secrets; update keeps `:previous` images and rolls back; guide `docs/INSTALL.md` | Dev | L |
| D-06 | ~~DB migrations framework~~ ✅ `config/sql/schema/0000-baseline.sql` (checked column-for-column against live) + `config/sbin/gencore-migrate` (checksums, adopts existing installs); tested fresh / re-run / new / edited / adopt | Dev | M |
| D-07 | ~~**Setup wizard** with live DNS checklist (+ optional Cloudflare API)~~ ✅ `panel/setup.php`: one-time setup code from `./gencore install`, first administrator, admin networks, live DNS checklist (A/MX/SPF/DKIM/DMARC/PTR) + Cloudflare "create missing records", Let's Encrypt switch; later a "Setup checklist" for super admins. CI drives it end to end | Dev | L |
| D-08 | ✅ Panel **Backup page** done (`panel/backup.php`: archives, download, test, delete, back up now, nightly schedule + retention, failure alert; `config/sbin/gencore-backup`). Off-site copies ✅ (rclone: SFTP or S3-compatible; panel card "Off-site copy", save + test, copy now; nightly copy after each backup with the same retention; credentials only in a root-only rclone config; failure alert; tested on the dev server with rclone's local backend). **Update button** ✅ (panel → Backups → Updates: current vs newest release, Update now → request in the settings volume → host cron `./gencore update-if-requested` (backup, update, health check, rollback) → outcome back in the panel; `./gencore enable-updates`, run by install) | Dev | L |
| D-08b | ~~`gencore backup` → encrypted portable archive; `gencore restore`~~ ✅ tar+zstd+GPG AES-256 with manifest; same layout from a bare-metal server (tested on the dev server); restore checks the archive before wiping; CI: backup → wipe → restore keeps mail, DKIM, sign-in. Optional restic incremental: later | Dev | L |
| D-08c | ~~Setup wizard: "Restore from backup" as first choice~~ ✅ upload or pick from `backups/`, check with the passphrase (shows host, date, messages, domain warnings), type RESTORE, live progress; CI: wrong passphrase changes nothing, restore brings data back | Dev | M |
| D-09 | ~~Image CI + signing, `ghcr.io/<org>/gencore-*`~~ ✅ `.github/workflows/release.yml`: on a tag `vX.Y.Z` (must match `VERSION`) runs the smoke test, then pushes all 10 images to `ghcr.io/<owner>/gencore/<service>:<version>` (+ `latest` for final releases), cosign keyless signatures; `./gencore install/update` pull instead of build when `GENCORE_IMAGE_PREFIX` names a registry (INSTALL.md). First real run: at the first release tag | Dev | M |
| D-10 | Full install + restore test on the separate clean machine | You + Dev | M |
| D-11 | Convert the dev server: final archive → remove bare-metal setup → `./gencore install` → restore | You + Ops | M |

## v0.3: Mailcow parity essentials (Apr–May 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| M-01 | ~~Quarantine (Rspamd → DB, panel + webmail, user digest, release)~~ ✅ refused-for-score mail is still refused but a copy is kept: Lua `gencore_quarantine` (idempotent; not viruses/blocks/outgoing, ≤10 MB) → Redis → `gencore-quarantine run` (cron 1 min) → files + `emailpanel.quarantine` (migration 0006, text preview) ; panel → Quarantine (preview as text, release/remove, bulk; domain admins for theirs; audited), webmail Settings → Quarantine (user asks, job delivers with `doveadm save`), daily digest 07:00 (`quarantine_digest`), kept `quarantine_days` (14). CI: refuse → held → preview → release → in INBOX. **Dev server:** plugin held (Rspamd reload, owner to approve) | Dev | XL |
| M-02 | ~~Allow/block lists global/domain/user (Rspamd multimap)~~ ✅ panel → Allow & block lists (address, @domain, IP/range; server, domain or mailbox; domain admins for their domains; hit counts); table `sender_lists` (migration 0002) → `gencore-ratelimit-sync` → `gencore_lists.map` → Lua plugin `gencore_lists` (most specific wins; allow needs SPF/DMARC not failing). CI scans with rspamc. **Dev server: plugin not yet loaded** (needs an Rspamd reload: owner to approve; `HOLD` in deploy-live) | Dev | M |
| M-03 | ~~Spam thresholds per domain/user (Rspamd settings)~~ ✅ panel → Spam filter: Junk/refuse scores for server, domain or mailbox (domain admins: their own), counters (checked/Junk/refused/learned); table `spam_settings` (migration 0003) → sync → `gencore_spam.map` → Lua prefilter `gencore_spam` (`task:set_settings`; mixed recipients = most lenient). CI checks the threshold per mailbox. **Dev server:** plugin held (Rspamd reload, owner to approve); the page says so | Dev | M |
| M-04 | ~~App passwords (2nd Dovecot passdb) + user 2FA in webmail~~ ✅ App passwords: `vmail.app_passwords` (migration 0004, SHA-256 of a 20-char random secret), Dovecot passdb `app_password` (tested in an isolated Dovecot 2.4 instance, incl. SQL quoting), webmail Settings → App passwords (make/show once/remove; refused for the webmail sign-in), panel mailbox → Devices (list/revoke; "sign out everywhere" with a new password removes them); switch `[mail] app_passwords` (off on the dev server until its Dovecot gets the passdb: reload, owner to approve). Two-step sign-in: TOTP + 10 one-time recovery codes (`zcommail.user_2fa`, migration 0005; replay-safe), webmail Settings → Two-step sign-in (QR via qrencode), code step on sign-in and when adding an account; live on the dev server for /app-next. CI covers both | Dev | L |
| M-05 | ~~Password policy~~ ✅ panel → Policies (length, character kinds, passphrase exemption, mailbox name, common passwords); enforced in the panel (new, change, import, Generate) and GenCore Mail (`/api/password-policy`, view `emailpanel.password_policy`, migration 0001); CI checks the webmail follows it | Dev | S |
| M-06 | ~~Alias domains, catch-all, BCC~~ ✅ domain page → Routing tab (server admins): alias domains, catch-all, copies of all received/sent mail (journal) per domain and per mailbox; all audited. Uses the existing Postfix SQL maps (no config change). CI checks them with postmap | Dev | S |
| M-07 | ~~Send-as & delegates GUI (sender-login maps)~~ ✅ delegates = panel → Shared mailboxes (existing, `zcom_shared_access`, "can send"); new: send as a group/alias address (`vmail.send_as`, migration 0007) in the same page, Postfix `sender_login_maps` union, webmail From list + check. CI: allowed member can send as `info@`, another mailbox is refused. **Dev server:** Postfix map line not applied yet (owner to approve; `postfix check` + reload) | Dev | M |
| M-08 | ~~DKIM manager (generate/rotate/live DNS check)~~ ✅ panel → DKIM keys: per domain the signing key, live "published" check with the record to copy, rotation (new selector → publish → switch → remove old), keys for new domains made automatically; `config/sbin/gencore-dkim`, Rspamd `selector_map`. CI rotates and checks the signature. **Dev server:** switching needs the new dkim_signing.conf (Rspamd reload, owner to approve) | Dev | M |
| M-09 | ~~Migrations: imapsync jobs (Gmail, M365 OAuth2, IMAP) with progress~~ ✅ panel → **Migrations** (`imports.php`): presets Gmail/Google Workspace, Microsoft 365, other IMAP; password or OAuth2 access token (XOAUTH2); optional "self-signed source"; bulk lines; progress bars, stop, run again (incremental), remove. `gencore-import` runs Dovecot `doveadm sync -1 -R` from `imapc:` (all folders + flags; source untouched; mail already here kept; Gmail virtual folders skipped), one job at a time, password only in a root-only job config inside Dovecot and wiped when the job ends; cron picks up queued jobs. Migrations 0009/0010. Tested on the dev server against an isolated Dovecot (13/13 copied, re-run copies 0); CI: USER1 → USER2 over IMAPS | Dev | L |
| M-10 | ~~Autodiscover/autoconfig/iOS `.mobileconfig` + DNS records~~ ✅ webmail `autoconfig.py`: Thunderbird/K-9 autoconfig, Outlook autodiscover (POX), Apple profile (mail + CalDAV + CardDAV, download link in webmail Settings); nginx `gencore-autoconfig.tmpl` on HTTP and HTTPS; domain DNS tab suggests `autoconfig.` CNAME + `_autodiscover._tcp` SRV. CI fetches all three. **Dev server:** `/app/api/*` endpoints live; the well-known paths need the nginx include (owner to approve) | Dev | M |
| M-11 | ~~Unbound, MTA-STS + TLS-RPT, outbound TLS policy/DANE (postfix-tlspol style)~~ ✅ MTA-STS policy served by the webmail (`/.well-known/mta-sts.txt` → `/app/api/mta-sts`), mode none/testing/enforce + DNS records per domain in panel → Policies; TLS-RPT record shown there and on the DNS tab; Docker: `mta-sts.`/`autoconfig.` names added to the certificate once they point here (`gencore-acme-names`). Own DNSSEC resolver (`unbound` service) for Postfix and Rspamd (block lists answer us, not a public resolver); Postfix `smtp_tls_security_level = dane` + `smtp_dns_support_level = dnssec`. Outbound MTA-STS enforcement (postfix-tlspol) not added: DANE covers the receivers that publish TLSA; revisit later. **Dev server:** policy endpoint live at `/app/api/mta-sts`; nginx route, DANE and Unbound held | Dev | L |
| M-12 | ~~Olefy macro scanning~~ ✅ own OLEFY/1.0 server `docker/olefy/gencore-olefy.py` (GPL; olevba from oletools 0.60.2 in a venv; per-file process with time limit), compose service `olefy` (`OLEFY=no` turns it off), Rspamd `external_services.conf` (Office types only) + `OLETOOLS` score 20 (auto-run + suspicious macro). CI: olefy reports AutoExec; a mail with such an attachment scores OLETOOLS. **Dev server:** not installed (needs oletools + the held Rspamd reload) | Dev | S |
| M-13 | ~~Spam learning from Junk / Not junk (imapsieve → rspamc)~~ ✅ Dovecot imapsieve: copy/move into Junk = spam, out of Junk (not to Trash) = ham → `gencore-learn` → Rspamd controller (Docker: trusts only the Dovecot address); works from every IMAP client. Panel → Spam filter shows learned counts. CI moves messages and checks the Bayes counters. **Dev server:** needs the Dovecot config block (reload, owner to approve) | Dev | S |
| M-14 | ~~Quota notifications, forwarding hosts, branding page, templates, system mail~~ ✅ panel → **Branding & notices** (`branding.php`): app/org name, help address, colour, logo (PNG/JPEG/WebP ≤150 KB, data URI) in `emailpanel.branding` → webmail `/brand` (logo, accent colour); notice sender; quota warnings (`gencore-quota-notify`, cron 15 min, levels 80/90/95, re-armed on cleanup, admin alert at the top level); editable templates for the quota notice and the quarantine digest (`config/python/gencore_notice.py`, delivered by `doveadm save`). Forwarding hosts = server-wide allow-list IP entries (hint on the lists page). Migration 0008. CI: notice delivered with the brand name; /brand override | Dev | L |
| M-15 | ~~Watchdog service + alerts; `/dav` public behind guard~~ ✅ `gencore-watchdog` (cron, every minute): probes SMTP 25/587, IMAP, HTTPS (alert after 2 failures, recovery note); server mode restarts a stopped core service (max 3/h, then "keeps stopping" alert; Docker: compose restart policy); optional heartbeat URL (healthchecks.io / Uptime Kuma push, `/fail` on trouble). Panel → Alerts "Watchdog" card. `/dav`: public with fail2ban jail `gencore-dav` (live since 2026-12-09, Docker guard jail). **Dev server:** auto-restart off (`watchdog_restart=0`) until the owner agrees | Dev | M |
| M-16 | ~~Wow: command palette (Ctrl+K), skeleton loaders~~ ✅ panel search = command palette (Ctrl+K / ⌘K or `/`): every sidebar page + quick actions, then mailboxes/domains/mail log; webmail skeleton loaders (lists, reader, folders, new settings sections) | Dev | M |

## v0.4: DLP & compliance (Jun–Jul 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| C-01 | ~~Rspamd `gencore_dlp` plugin: detectors (card/Luhn, CNIC, IBAN, dictionaries, attachments, recipients)~~ ✅ `config/rspamd/lua.local.d/gencore_dlp.lua` (prefilter): card (Luhn), CNIC, IBAN (mod-97), word lists, PCRE pattern, attachment endings; sent/arriving/both, scope */@domain/address, outside recipients only, any/all; monitor (GENCORE_DLP) or block (5.7.1 with the rule name); incidents with masked samples to Redis → `gencore-dlp run` (cron) → `emailpanel.dlp_incidents`, hit counters, alert on blocks. Map from `gencore-ratelimit-sync` (`gencore_dlp.map`, JSON per rule + local domains). Tested on a throwaway Rspamd (5 cases) and in CI. **Dev server:** plugin held with the other Rspamd changes | Dev | XL |
| C-02 | ~~Rules GUI (editor, monitor mode), map sync via controller~~ ✅ panel → **Data protection** (`dlp.php`): rules list (hits, on/off, delete), editor, ready-made starters (cards, CNIC, patient words, spreadsheets) in monitor mode; audited | Dev | L |
| C-03 | ~~"Test a message" sandbox with highlighted matches~~ ✅ verdict from Rspamd (`gencore-dlp test` via controller) + matches highlighted in the panel (same detectors in PHP) | Dev | M |
| C-04 | ~~Hold-for-approval queue + approver groups + audit~~ ✅ DLP rule mode **hold**: Rspamd custom action `quarantine` (`actions.conf`, set only by `gencore_dlp` with a "least" pre-result, so DKIM signing still runs) → the milter puts the message in Postfix's hold queue. `gencore-dlp run` records it (`dlp_holds`, migration 0012), alerts the admins and tells the sender; panel → Data protection → **Held**: view, approve (`postsuper -H`, leaves signed, no rescan), refuse (`postsuper -d`); undecided after `dlp_hold_days` (3) = refused; notices `dlp_held/released/rejected`; all audited. Approvers = global admins (separate approver groups later if asked). **Dev server:** plugin + actions.conf held | Dev | L |
| C-05 | ~~Incidents, reports~~ ✅ Incidents list (filter by rule, reviewed/reopen, masked samples), 30-day CSV export (formula-safe), retention `dlp_keep_days` (180), a "Data protection" section in the weekly report email | Dev | M |
| C-06 | ~~Disclaimers per domain + external-sender banner~~ ✅ Rspamd `gencore_mailtext.lua`: disclaimer (plain + HTML) on mail sent outside, added in a prefilter so DKIM covers it (verified R_DKIM_ALLOW; Content-Type changes sent through the milter reply); signed/encrypted mail untouched; subject tag + `X-GenCore-External` on mail from outside. Panel → Data protection → Disclaimer & tag. One disclaimer for all domains (per-domain later if asked). **Dev server:** plugin held | Dev | M |
| C-07 | ~~Attachment policy~~ ✅ Rspamd `gencore_attach.lua` (prefilter): blocked file types by name, by magic bytes (renamed programs) and inside archives; optional size limit and password-protected archives; mail from outside (default) or both; refuse (5.7.1 naming the file) or Junk; incidents as "Attachment policy". **On by default** with a list of 30 program/script types. Panel → Data protection → Attachments. **Dev server:** plugin held | Dev | M |
| C-08 | Archive/journal store (hash chain), search, export | Dev | XL |
| C-09 | ~~Retention policies + legal hold~~ ✅ `retention_policies` + `legal_holds` (migration 0014); `gencore-retention run` (nightly 03:40) expunges mail saved before N days per scope (*/@domain/address) and folder (or all), audited; preview through the controller; legal hold (address or @domain) skips retention, blocks mailbox deletion in the panel, and keeps the files of a mailbox deleted earlier (`gencore-purge-deleted`). Panel → Data protection → Retention. No policy by default (nothing removed). Users can still delete their own mail: full immutability = C-08 archive | Dev | L |
| C-10 | 🟡 Medical dictionary + rule pack for azzmedical; 2-week monitor pilot. **Dev part done:** Data protection → "+ Medical pack": 6 monitor-mode rules (patient records, lab/imaging results, prescriptions, ICD-10 codes with a diagnosis word, CNIC with patient words, data exports xlsx/csv/hl7/dcm…); skips rules that exist. **Left (owner):** add the pack on the live server once the Rspamd plugins are approved, run 2 weeks, tune words, then switch useful rules to Hold/Block | You + Dev | M |
| C-11 | ~~Wow: live mail-flow ribbon on the dashboard~~ ✅ dashboard card "Live mail flow" (global admins): the newest 40 events of the last 24 h (received, sent, retrying, bounced, refused at the door, data protection stops) as coloured cards that slide in; polls `api.php?a=flow` every 20 s (paused in hidden tabs), each card opens the message trace; respects reduced motion | Dev | M |

## v0.5: Identity & integrations (Aug–Sep 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| I-01 | LDAP/AD auth (Dovecot passdb + panel/webmail) | Dev | L |
| I-02 | OIDC SSO (Entra ID, Google, Keycloak) for webmail and panel | Dev | L |
| I-03 | ~~REST API with scoped keys + OpenAPI page; webhooks~~ ✅ `api-v1.php` (`?r=/v1/...`, bearer `gck_<prefix>_<secret>`, SHA-256 stored, scopes, optional domain limit, expiry): domains, mailboxes (list/read/create/PATCH name, quota, active, password), forwardings, stats, maillog, dlp/incidents; OpenAPI 3 at `?r=/v1/openapi.json`; changes audited as `api:<name>`. Webhooks: alert events POSTed as JSON, HMAC-SHA256 signed (`gencore-webhooks`, cron every minute, test through the controller). Panel → API & webhooks. Migration 0015 | Dev | L |
| I-04 | Mailing lists on mlmmj: GUI, RFC 8058 one-click unsubscribe, DMARC-safe From rewrite, DKIM, double opt-in, members-only posting, moderation queue, bounces, archive | Dev | L |
| I-05 | Resources (rooms) via Radicale scheduling | Dev | M |
| I-06 | ~~Per-user TLS enforcement~~ ✅ per recipient domain: `vmail.tls_policy` (migration 0013) → Postfix `smtp_tls_policy_maps` (`mysql/tls_policy.cf`): always encrypted / verified (MX name or domain) / DANE only; panel → Policies → Encrypted delivery to chosen domains. Clients already need TLS (submission). **Dev server:** Postfix map held | Dev | S |
| I-07 | ~~Wow: Security Center attack map~~ ✅ Security Center → "Where attacks come from": world map (Natural Earth 1:110m, `panel/worldmap-lib.php` from `tools/make-worldmap.py`) with pulsing points for failed sign-ins, refused SMTP clients and bans of the last 24 h, grouped per ~1°, sized by count, plus a top-countries table; `gencore-attackmap` via the controller, cached 5 min. Needs the DB-IP Lite database: Docker controller has `python3-maxminddb`, a `geo` volume, a first fetch in the background and a monthly refresh (`GENCORE_GEO=0` turns it off); dev server: installed 2026-12-10, cron `gencore-geoupdate` | Dev | M |

## v0.6: Scale & polish (Oct 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| S-01 | Multi-worker webmail (shared session state, SSE fan-out) | Dev | L |
| S-02 | ~~Full-text search (Dovecot Flatcurve)~~ ✅ Docker image adds `dovecot-flatcurve`; `dovecot.conf`: `fts` + `fts_flatcurve` plugins, index built as mail arrives (`fts_autoindex`), missing mail indexed on search, English tokenizers. Webmail and IMAP apps search bodies through it. **Dev server:** held (needs `apt install dovecot-flatcurve` + the config block + Dovecot reload) | Dev | M |
| S-03 | ~~Message trace view~~ ✅ panel `trace.php` (Mail Log → details → Full trace; global admins): sender, client, verdict, per-recipient results, DLP hold, and the raw Postfix/Dovecot/Rspamd log lines for the message's queue ids + Message-ID (`gencore-trace` via the controller; rotated and .gz logs, only files from the message's time on) | Dev | M |
| S-04 | ~~Lookalike-domain / BEC detection~~ ✅ Rspamd `gencore_bec.lua` on mail from outside: `GENCORE_LOOKALIKE` (one/two letters off, look-alike letters rn/m 1/l 0/o…, our name inside another domain or another ending; subdomains of ours excluded; default score 6 = Junk) and `GENCORE_IMPERSONATION` (display name = full name of one of our mailboxes on an outside address; default 3). Map from `gencore-ratelimit-sync`; panel → Spam filter → Impersonation. **Dev server:** plugin held | Dev | M |
| S-05 | S/MIME + secure-message portal (DLP "require encryption") | Dev | XL |
| S-06 | ~~Log viewers for every service~~ ✅ panel → Administration → **Logs** (`logs.php`, global admins): 21 logs in 5 groups (mail, web, security, jobs), newest 100–2000 lines, text filter over the newest 32 MB, errors/warnings coloured, audited; `gencore-logs` reads only its fixed list through the controller | Dev | M |
| S-07 | i18n: English, Urdu, Arabic (RTL) | Dev | L |
| S-08 | ~~Tuning for 2,000–5,000 mailboxes~~ ✅ `docs/SCALING.md` (hardware table, `.env` knobs per size, host sysctl). Knobs with defaults in `docker/defaults.env` / compose: `IMAP_PROCESS_LIMIT`, `LOGIN_PROCESSES` (imap-login high-performance mode), `POSTFIX_PROCESS_LIMIT`, `DB_BUFFER_POOL`, `DB_MAX_CONNECTIONS`; Dovecot auth cache 5 min. Numbers are estimates until G-02. Dev server unchanged (small) | Dev | M |
| S-09 | ~~Wow: view transitions, brand theming~~ ✅ Panel: cross-page view transitions (`@view-transition`, sidebar stays, content fades/slides; off with reduced motion); the Branding colour now themes the panel too (`p2_brand_color()` sets `--tblr-primary`); Branding page: live preview + WCAG contrast check of white text. Webmail (/app-next): app/folder/account changes run as view transitions (one shared hashchange listener in `state.tsx`), rail stays put | Dev | M |

## v1.0: GA (Nov 2027)
| ID | Task | Who | Size |
|---|---|---|---|
| G-01 | External pentest + fixes | You (vendor) + Dev | L |
| G-02 | Load test: 2,000 mailboxes / 500 concurrent webmail | Dev | M |
| G-03 | Docs site (admin + user guides, install, upgrade) | Dev | L |
| G-04 | Upgrade matrix 0.2 → 1.0, backup/restore drill | Dev | M |
| G-05 | Public release, website, support process | You | M |

## Decisions waiting on you
Decided 2026-12-08: GitHub remote ✅ · GPL-3.0 ✅ · this server is the **dev** server and converts to Docker at D-11 ✅ · mailing lists = mlmmj to industry rules ✅ · backup = portable encrypted archive, destination chosen by the user ✅.

Still open:
1. ~~Phase 0 go-ahead~~ ✅ 2026-12-09
2. ~~Off-site target~~ ✅ private GitHub release (2026-12-09)
