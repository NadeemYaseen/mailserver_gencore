# GenCore Mail: feature catalogue (mailcow comparison and filter)

Sources (2026-12-08):
- docs.mailcow.email (feature list and components)
- `mailcow-dockerized` master: `docker-compose.yml` (18 containers) and the UI templates `data/web/templates/{admin,mailbox,user}/*.twig`, which give the full tab inventory of the mailcow UI
- a full read-through of what GenCore already ships (`panel/`, `webmail/`, `config/`)

## How features were filtered

A feature is **genuine** (worth building) if it does at least one of:

1. **Deliverability or correctness:** mail arrives and is trusted (DKIM, MTA-STS, DNSSEC resolver, PTR checks…).
2. **Security:** it stops abuse or account takeover (2FA, app passwords, quarantine, rate limits, macro scanning…).
3. **Compliance:** a clinic or regulated customer needs it (DLP, archiving, retention, audit, disclaimers).
4. **Day-to-day admin without a shell:** it replaces an SSH task with a GUI (GenCore's audience prefers GUI).
5. **Migration and onboarding:** it gets customers in from other providers (imapsync, autodiscover).

A feature is **dropped** if it is only there because of mailcow's architecture, already exists in GenCore in a better form, or serves too few users to justify maintenance.

Legend: ✅ GenCore already has it · 🟡 partial · ❌ missing · ⛔ deliberately not doing.
Priority: **P1** = needed for a 1.0 product · **P2** = strong differentiator or common request · **P3** = nice to have.

---

## A. Domains and mailboxes

| mailcow feature | GenCore today | Verdict | Prio |
|---|---|---|---|
| Domains: add/edit/limits (max mailboxes, quota) | ✅ Domain settings, All domains | keep; add per-domain **max mailboxes / max quota** limits | P1 |
| Mailboxes: create/edit/quota/disable | ✅ mailbox page (9 tabs) | keep | — |
| Mailbox **templates** / domain templates | ❌ | genuine (consistent onboarding) | P3 |
| Mailbox aliases | ✅ Aliases | keep | — |
| **Domain aliases** (alias-domain.com → domain.com) | 🟡 Postfix maps exist (`domain_alias_maps.cf`), no GUI | genuine: add GUI | P1 |
| Catch-all | 🟡 maps exist, no GUI | genuine: add GUI (with a warning about spam) | P2 |
| Groups / distribution lists | ✅ Mailing lists (aliases); mlmmj helper present but not installed | keep; finish real lists (subscribe/unsubscribe/moderation) | P2 |
| Shared mailboxes | ✅ Shared mailboxes (ACL sync) | keep | — |
| **Send-as / sender ACL** (delegates) | 🟡 via shared mailboxes only | genuine: explicit "may send as" GUI | P1 |
| **Resources** (rooms, equipment, auto-accept invites) | ❌ | genuine for offices and clinics (rooms) | P3 |
| BCC maps (sender/recipient) | 🟡 maps exist, no GUI | genuine: becomes the basis for **journaling** (see DLP/compliance) | P2 |
| Recipient maps (rewrite) | ❌ | genuine but rare | P3 |
| Per-domain / per-mailbox **rate limits** | ✅ Sending limits (better than mailcow: live view) | keep | — |
| Quota notifications (80/95 %) | 🟡 usage cron; no user mail | genuine | P1 |
| Delete with grace period | ✅ 90 days | keep | — |
| Bulk import (CSV) | ✅ import.php | keep | — |

## B. Security and authentication

| mailcow feature | GenCore today | Verdict | Prio |
|---|---|---|---|
| Admin 2FA: TOTP, WebAuthn | ✅ TOTP + **passkeys** (better than mailcow) | keep | — |
| Yubikey OTP | ❌ | ⛔ superseded by WebAuthn | — |
| **User 2FA** (webmail) | ❌ (admin only) | genuine | P1 |
| **App passwords** (IMAP/SMTP/DAV per device, revocable) | ❌ | genuine: needed once user 2FA exists | P1 |
| Password policy (length, complexity) | ❌ | genuine | P1 |
| Fail2ban-like with GUI | ✅ Security Center › Fail2ban (ban/unban, history) | keep | — |
| Forwarding hosts whitelist | ❌ | genuine (for scanners/printers and relays) | P2 |
| Per-mailbox allowed networks | ✅ "Allowed networks", Office preset | keep (mailcow lacks it) | — |
| Per-user TLS enforcement in/out | ❌ | genuine (compliance) | P2 |
| **Outbound TLS policy maps, MTA-STS/DANE resolver** (postfix-tlspol) | ❌ | genuine: deliverability and compliance | P1 |
| **Inbound MTA-STS + TLS-RPT** for own domains | ❌ | genuine | P1 |
| Unbound (local DNSSEC resolver) | ❌ uses system resolver | genuine: DNSBLs block public resolvers; needed for DANE | P1 |
| LDAP / AD auth | ❌ | genuine for larger customers | P2 |
| OIDC / Keycloak SSO | ❌ | genuine (Microsoft Entra, Google, Keycloak) | P2 |
| OAuth2 provider (mailcow as IdP) | ❌ | ⛔ low value | — |
| Forwarding audit | ✅ (mailcow lacks it) | keep | — |
| Lockdown (emergency account lock) | ✅ (mailcow lacks it) | keep | — |

## C. Spam, virus and content

| mailcow feature | GenCore today | Verdict | Prio |
|---|---|---|---|
| Rspamd + ClamAV | ✅ | keep | — |
| **Quarantine** (hold, release, delete, notify user with digest) | ❌ (spam → Junk, rejects lost) | genuine: biggest gap | P1 |
| Per-user spam thresholds | ❌ (global 4/6/15) | genuine | P2 |
| Per-domain / per-user **allow and block lists** | 🟡 "Block sender" in webmail only | genuine: admin + user GUI | P1 |
| Global regex filters (in/out) | ❌ | genuine: becomes part of the **DLP engine** | P1 |
| Rspamd settings maps GUI | ❌ | partly genuine (expose a few safe knobs only) | P3 |
| **Spam learning** from Junk / Not junk (imapsieve → rspamc learn) | ❓ verify in webmail | genuine | P1 |
| Olefy: Office macro scanning | ❌ | genuine (macro phishing is a top threat) | P1 |
| Temporary **spam aliases** (expiring addresses) | ❌ | nice, low effort | P3 |
| Subject tagging / plus-address to folder | 🟡 `recipient_delimiter=+` | expose as a user setting | P3 |
| **Domain-wide footer / disclaimer** | ❌ | genuine (legal footer, medical confidentiality notice) | P1 |
| Admin sieve pre/post filters per mailbox | 🟡 filter scripts tab (view) | keep, add edit | P2 |

## D. Migration, clients and sync

| mailcow feature | GenCore today | Verdict | Prio |
|---|---|---|---|
| **Sync jobs (imapsync)**, incl. OAuth2 for M365/Google | ❌ | genuine: onboarding from Gmail/M365 is a sales enabler | P1 |
| **Autodiscover / autoconfig** (Outlook, Thunderbird, iOS profile) | ❌ | genuine | P1 |
| ActiveSync (SOGo EAS) | ❌ | ⛔ for now: SOGo is heavy and EAS licensing is grey; offer CalDAV/CardDAV + iOS profile + Outlook via IMAP. Revisit later. | — |
| SOGo webmail/groupware | GenCore Mail PWA + Radicale | ⛔ ours is better; keep Radicale | — |
| CalDAV/CardDAV | ✅ Radicale | keep; open to the internet behind fail2ban (currently office-only) | P1 |
| Full-text search (Flatcurve/FTS) | ❌ | genuine (large mailboxes) | P2 |
| Pushover notifications | ❌ | ⛔ already have web push in PWA | — |

## E. Platform and operations

| mailcow feature | GenCore today | Verdict | Prio |
|---|---|---|---|
| **Docker Compose deployment** | ❌ (bare-metal Debian) | genuine: required for "easy install" | P1 |
| ACME container (auto certificates for all domains, SAN) | 🟡 certbot, single name | genuine: per-domain `mail.`/`autodiscover.`/`mta-sts.` names | P1 |
| Watchdog (health checks, auto-restart, alert) | 🟡 dashboard health + alerts cron | genuine: make it a service | P1 |
| **update.sh** (one-command update) | ❌ | genuine: plus a GUI "Update available" | P1 |
| **backup_and_restore.sh** | 🟡 nightly snapshot, same disk | genuine: add off-site (S3/SFTP/restic), restore GUI | P1 |
| Queue manager | ✅ Queue | keep | — |
| Log viewers (Postfix, Dovecot, Rspamd, API, ACME…) | 🟡 Mail Log | extend to all services | P2 |
| REST API with keys (read-only / read-write) | 🟡 internal `api.php` | genuine (automation, integrations) | P2 |
| UI customisation (logo, colours, login text) | 🟡 config constants | genuine: GUI "Branding" page (white-label) | P1 |
| System mails (message all users) | ❌ | genuine and cheap | P3 |
| Memcached, dockerapi, ofelia | — | ⛔ architecture-specific (we use our own controller and cron) | — |
| DMARC report viewer | ✅ (mailcow lacks it) | keep | — |
| Weekly report | ✅ (mailcow lacks it) | keep | — |

---

## F. Beyond mailcow: GenCore differentiators to build

These are not in mailcow, but customers (medical first) need them.

| Feature | Why | Prio |
|---|---|---|
| **DLP (Data Loss Prevention)** | Stop patient data, ID numbers (CNIC), card numbers and confidential keywords leaving by mail. Actions: block, quarantine for approval, require encryption, notify the sender's manager, add a warning banner. | P1 |
| **Attachment policy** | Block or quarantine by file type and real MIME type, encrypted archives, executables, size per direction | P1 |
| **Approval workflow** | A DLP-held message is released by an approver in the panel; the decision is audited | P1 |
| **Archiving / journaling** | Immutable copy of all mail (BCC journal → archive store), searchable, export | P2 |
| **Retention policies and legal hold** | Auto-delete after N years; holds override; required by regulators | P2 |
| **External-sender banner** | "This message came from outside the organisation", a strong anti-phishing measure | P1 |
| **Lookalike-domain / display-name spoof detection** | Business email compromise protection | P2 |
| **Message trace** (one view: received → filtered → delivered, per message) | Support time saver; the Mail Log is half of it | P2 |
| **Setup wizard (first-run GUI)** | Domain, admin, DNS check with live green ticks, certificates, so no CLI is needed after `docker compose up` | P1 |
| **DNS health with one-click fixes** (Cloudflare API) | Most install failures are DNS | P2 |
| **Encrypted mail** (S/MIME certs managed in panel; "secure message" portal link for external recipients) | DLP "require encryption" action | P3 |

---

## Summary: what we build

- **P1 (1.0):** Docker + installer + setup wizard; quarantine; allow/block lists; DLP + attachment policy + approval + disclaimers + external banner; app passwords + user 2FA + password policy; autodiscover/autoconfig; imapsync migration; MTA-STS/TLS-RPT/DANE + Unbound; Olefy; ACME multi-name; watchdog; update + off-site backup GUI; domain aliases + catch-all GUI; send-as GUI; quota notifications; branding GUI; spam learning; DAV opened safely.
- **P2:** archiving, retention, legal hold; LDAP/OIDC; per-user spam settings; FTS; REST API; message trace; forwarding hosts; TLS enforcement per user; BCC/journal GUI; real mailing lists; log viewers; lookalike detection; DNS auto-fix.
- **P3:** templates, resources, recipient maps, spam aliases, system mails, S/MIME/portal, Rspamd knobs.
- **Not doing:** SOGo, ActiveSync (for now), Yubikey OTP, Pushover, OAuth2 IdP, memcached/dockerapi/ofelia.

---

## H. Status on 2026-12-11 (after roadmap v0.2–v0.5)

Of the 59 comparable mailcow features, **52 are built** (all P1 gaps closed), plus the section F extras mailcow does
not have. Left:

| Feature | Status | Priority | Note |
|---|---|---|---|
| **Relay hosts / transport maps** (send through a smarthost, per domain or destination) | ❌ (not in the original catalogue) | P2 | useful when the server's IP has a poor reputation or port 25 is blocked |
| Global regex filters (inbound/outbound) | ❌ | P3 | outbound is largely covered by DLP rules; inbound by allow/block lists |
| Admin Sieve pre/post filters per mailbox | ❌ | P3 | users have their own rules in the webmail |
| Temporary **spam aliases** (expiring addresses) | ❌ | P3 | |
| Recipient maps (rewrite a recipient) | ❌ | P3 | aliases and forwarding cover most cases |
| Mailbox templates (quota/services bundles) | 🟡 signature templates and domain limits only | P3 | |
| Plus-address handling choice (folder or subject tag) | 🟡 folder only (`lmtp_save_to_detail_mailbox`) | P3 | |
| Rspamd web UI link for experts | ⛔ for now | P3 | the panel covers spam settings; the UI stays on localhost |
| **ActiveSync** (SOGo EAS), SOGo groupware | ⛔ | — | the only large functional gap: Outlook desktop has no CalDAV/CardDAV. Phones and Thunderbird use IMAP + CalDAV/CardDAV. A future option is Z-Push or SOGo as an optional container |
| Yubikey OTP, Pushover, OAuth2 provider | ⛔ | — | passkeys, webhooks and OIDC sign-in cover the need |

## G. Gap count and how each gap gets built (2026-12-08)

Comparable mailcow features catalogued: **65**. We deliberately skip 6 (SOGo, ActiveSync, Yubikey OTP, Pushover, OAuth2 IdP, memcached/dockerapi/ofelia). Of the remaining **59**:

| Status | Count | Share |
|---|---|---|
| ✅ Have (5 of these are GenCore-only extras mailcow lacks) | 18 | 31 % |
| 🟡 Partial (backend exists, GUI or enforcement missing) | 15 | 25 % |
| ❌ Missing | 26 | 44 % |

The architecture blocks none of them: mailcow runs the **same engines** (Postfix, Dovecot, Rspamd, ClamAV, MariaDB, Redis). Every gap is configuration, GUI or a service we write.

| Build type | Features | Rough effort |
|---|---|---|
| **1. Turn on in existing engines** (config + small glue) | Unbound resolver, MTA-STS/TLS-RPT, outbound TLS policy/DANE, Olefy, spam learning (imapsieve), quota warnings, full-text search (Dovecot Flatcurve), autoconfig/autodiscover, multi-name certificates | 2–3 weeks |
| **2. GUI on data/maps that already exist** | Domain aliases, catch-all, BCC/journal, send-as delegates (sender-login map), DKIM manager, allow/block lists (Rspamd multimap), per-domain/user spam thresholds (Rspamd settings), forwarding hosts, password policy, branding, templates, system mails, log viewers | 4–6 weeks |
| **3. New service + GUI** | Quarantine (Rspamd → DB → panel/webmail + digest), app passwords (2nd Dovecot passdb), user 2FA, imapsync migrations, REST API keys, watchdog, update button, off-site backup, LDAP/OIDC, resources, real mailing lists (mlmmj) | 12–16 weeks |
| **4. Replace what is there** | Sending-limit enforcement (Rspamd rules from DB, replacing the iRedAPD leftovers), sudo helpers → controller service, bare-metal → Docker + setup wizard, webmail frontend rebuild | 10–14 weeks |
| **5. Beyond mailcow** (section F) | DLP, attachment policy, approvals, disclaimers, external banner, archiving, retention/legal hold, message trace, lookalike detection, DNS auto-fix, S/MIME | 10–14 weeks |
