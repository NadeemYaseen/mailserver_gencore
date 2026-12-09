# Security review (roadmap F-06 / F-07 / F-08)

Review of 2026-12-09, by reading the code of the panel, the root helpers and the webmail API, and checking the live nginx/Rspamd/fail2ban setup. No external pentest yet (that is G-01 before v1.0).

## Fixed during the review
| # | Severity | Finding | Fix |
|---|---|---|---|
| 1 | High | The installer's networks (`103.151.46.0/23`, `157.20.146–147.0/24`, `125.62.90.0/24`, `2400:3fa0::/32`) were allowed into `/admin` and `/dav`, ignored by fail2ban, and treated as **trusted by the alert job** (no alert on their sign-ins). | Removed everywhere (nginx, fail2ban, panel, helpers). |
| 2 | High | Installer SSH key still authorised; SSH password logins on; all DB passwords known to the installer. | Key removed, keys-only SSH, 8 DB passwords rotated. The postmaster@ mailbox password is still the installer's: **owner to change**. |
| 3 | Medium | Deleted mailboxes' mail was never purged (the panel promised "kept 90 days, then removed"; the purge job belonged to iRedAdmin, which is not installed). | `gencore-purge-deleted`, daily, with path checks and audit entries. |
| 4 | Medium | Bulk "new passwords" in the panel did not end GenCore Mail sessions (only Roundcube's, which does not exist). | Calls `zmail-signout` like the single-mailbox action. |
| 5 | Medium | Sending limits set in the panel were not enforced (iRedAPD not running). | Rspamd plugin `gencore_limits` (F-04). |
| 6 | Low | Blacklist/reputation checks queried the installer's server IP, so a listing of this server would go unnoticed. | Uses 163.61.136.162 (to come from settings in F-03). |
| 7 | Low | Panel fail2ban whitelist editor wrote to a missing file; removing a single IP failed. | Fixed in `email-panel-f2b`. |
| 8 | Low | Radicale (`/dav`) brute force reached Dovecot only from 127.0.0.1, so no jail could see it. | fail2ban jail `gencore-dav` on Radicale's log (real IP via X-Forwarded-For) + nginx rate limit. |
| 9 | Info | A rule name with a carriage return went into a Sieve comment line. | `\r` stripped like `\n`. |

## Checked and found sound
- **Webmail sessions** (`auth.py`): cookie = random session id + random key; DB stores only sha256(id) and mailbox passwords encrypted with AES-GCM under the cookie key. SameSite=Strict, HttpOnly, Secure. Lockout per IP (10) and per mailbox (5) in 15 minutes, fail2ban jail, nginx 10/min on login.
- **CSRF**: webmail requires header `X-ZM: 1` on every non-GET (forces a CORS preflight, never allowed). Panel: token on every POST form (`verify_csrf`), except the sign-in form (acceptable: SameSite=Strict, IP allow list, 2FA). `api.php` is read-only.
- **Client IP**: nginx overwrites `X-Real-IP` / `X-Forwarded-For`; the API listens on 127.0.0.1 only.
- **Message HTML**: nh3 allow-list, no SVG/MathML/script/iframe/forms; `style=""` CSS allow-list without `url()`. Messages render in a sandboxed `srcdoc` frame (no scripts) with its own CSP: no remote loads until the user clicks *Show pictures*.
- **Attachments**: downloaded as `application/octet-stream` unless a raster image or PDF, always with `nosniff` and `CSP: default-src 'none'; sandbox`.
- **Uploads**: random 96-bit ids, strict id format on read, per-session directory, 25 MB cap, purged after 24 h.
- **Account scoping**: every mailbox API call checks the mailbox is in the caller's session.
- **Web push**: endpoints must be https on an anchored allow-list of push services (no SSRF).
- **Sieve**: all user values quoted with backslash/quote escaping; numbers forced to integers.
- **Root helpers** (`email-panel-tool`, `-f2b`, `-mlmmj`): fixed sudo allow-list, every argument validated by regex, no shell; hand-built SQL only takes values that cannot contain quotes or backslashes.
- **WebAuthn** (F-08): one-time 5-minute challenge, ceremony type, exact origin, RP-ID hash, user-presence flag, credential bound to the user, signature (ES256/RS256/EdDSA), signature counter. RP ID comes from an allow-list, not the raw Host header. **Decision: keep** (no library needed); re-check if attestation or resident-key login is added.

## Still open (scheduled)
- **F-09** Mailbox password hashes are SSHA512 (salted, but fast): move to ARGON2ID with re-hash on login.
- **F-10** Sudo helpers → controller service with an allow-list and HMAC (prerequisite for Docker).
- **F-03** Hard-coded site values (domain, IPs, hosts) → one settings source.
- PHPStan with a baseline in CI, then tighten.
- Optional: CSRF token on the panel sign-in form; DLP policy for user forwarding rules to outside addresses (v0.4).
