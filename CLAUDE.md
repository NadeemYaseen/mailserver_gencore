# CLAUDE.md: GenCore Mail repo

The product repo for **GenCore Mail**, a self-hosted mail platform. How it works is in `docs/ARCHITECTURE.md`, the plan in `docs/ROADMAP.md` (tasks in `docs/TASKS.md`; tick them as you finish), feature decisions in `docs/FEATURES.md`, and design rules in `docs/UI-GUIDE.md`. Read the UI guide before touching any screen.

## Where things come from
- Imported on 2026-12-08 from mail.azzmedical.info, the **dev server** (live, for testing; it converts to Docker at roadmap task D-11). Ops notes for that server are in `/root/CLAUDE.md` and `/root/HANDOVER.md` on the host.
- `panel/` = `/opt/www/email-admin` · `webmail/server/zcommail` = `/opt/zcom-mail/server/zcommail` · `webmail/next` = the webmail (Preact + Vite), built into `/opt/zcom-mail/web-next` and served at `/app/` (the vendor's compiled webmail was removed on 2026-12-18) · `config/` = `/etc/...` snapshot.
- **Deploying to the dev server:** since 2026-12-11 (D-11) it runs the Docker stack from `/opt/gencore`, a clone of this repo. Commit here, then `cd /opt/gencore && ./gencore update` (pulls from this repo, rebuilds, migrates, checks health, rolls back on failure). `tools/deploy-live.sh` only applies to the old bare-metal layout and is kept for reference.
- Before every commit: `tools/lint.sh` and `tools/leak-check.sh`.

## Hard rules
- **Never commit secrets.** Real configs are git-ignored. Only `*.example` files with `__PLACEHOLDER__` values go in. Run a leak check before every commit (grep for any value from `/root/.gencore-secrets`; it must find nothing). Never print secret values in output.
- **Brand:** user-facing name "GenCore" / "GenCore Mail". The internal names `zcom-mail`, `zcommail`, `email-panel` are legacy; rename them per roadmap v0.1, not ad hoc.
- **UI:** reuse the Tabler + `style.css` components and `p2_icon` style in the panel, and the webmail CSS tokens in the webmail. No new frameworks. Every feature ships with a GUI.
- Every admin action writes to `audit_log`. Every new setting gets a sensible default, so a fresh install works with zero config.
- PHP: `php -l` on every changed file. Python: keep FastAPI patterns from `main.py`. Shell: `set -euo pipefail`, and validate inputs (see `config/sbin/email-panel-mlmmj`).

## Architecture notes
- **Site settings:** never hard-code a host, domain, IP, email or timezone. Use `/etc/gencore/site.conf`: PHP `SITE_HOST`/`SITE_DOMAIN`/`SITE_ADMIN`/`SITE_PUBLIC_IPS`/`SITE_OFFICE_NETS` (`panel/site.php`), Python `from gencore_site import SITE`, shell `site KEY default`. New keys need a default.
- Data: MariaDB `vmail` (iRedMail-style schema: `mailbox`, `domain`, `alias`, `forwardings`…), `emailpanel` (2FA, audit, events, metrics, dmarc, settings), `zcommail` (webmail), `fail2ban` (ban history). The sending-limit tables `throttle`/`throttle_tracking` are in `emailpanel` (moved from `iredapd` in F-05; `iredapd`/`iredadmin` DBs dropped). Schema changes go in `config/sql/migrations/NNNN-<name>.sql` (applied by `config/sbin/gencore-migrate`; never edit an applied one; see `config/sql/README.md`).
- The panel performs root actions through `gencore-controller` (`config/sbin/gencore-controller`, PHP client `panel/controller-lib.php`: `controller_json('tool'|'f2b', [...])`). A new root action = a helper sub-command + an entry in the controller's `HELPERS` allow-list. Never add sudo rules. In Docker the controller is its own container.
- Rate limits: the panel writes `emailpanel.throttle`, `gencore-ratelimit-sync` (cron, every minute) writes the map for the Rspamd plugin `gencore_limits` and copies usage back. Use the same pattern for DLP rules and allow/block lists.

## Git and licence
- Default branch `main`, remote `origin` = github.com/NadeemYaseen/mailserver_gencore.
- Licence **GPL-3.0** (`LICENSE`). New source files get `SPDX-License-Identifier: GPL-3.0-or-later`. Never paste code from the compiled webmail bundle.
- End commit messages with the `Co-Authored-By` line from the session's instructions.

## Demo account and reference screenshots
- `demo@azzmedical.info` (512 MB, created 2026-12-08 for screenshots; password in `/root/.gencore-demo` on the server, root-only). Its content is fictional: `tools/seed-demo.py` fills it.
- `tools/capture-webmail.py` captures every webmail screen (desktop + mobile, light + dark) into `docs/screens/`. It needs Playwright Chromium (install it in a throwaway venv, not system-wide). The app saves theme/layout per user in `zcommail.user_settings`, and the script resets the demo row.
- Webmail writes need the header `X-ZM: 1` (CSRF guard in `main.py`).
