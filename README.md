# GenCore Mail

A self-hosted mail platform: Postfix, Dovecot and Rspamd underneath, with a modern admin panel and a PWA webmail on top. Everything is manageable from the browser.

> Status: **pre-release (v0.1 Foundation)**. Today it runs bare-metal on Debian 13. Docker and a one-command install arrive in v0.2.

| Part | Path | Tech |
|---|---|---|
| Admin panel ("Email Panel") | `panel/` | PHP 8.4, Tabler 1.7, ApexCharts |
| Webmail ("GenCore Mail") | `webmail/server` (API), `webmail/web` (built PWA) | Python FastAPI; compiled SPA |
| Server configuration | `config/` | Postfix 3.10, Dovecot 2.4, Rspamd 3.12, ClamAV, MariaDB 11.8, nginx, Radicale, fail2ban, nftables |
| Docs | `docs/` | [ARCHITECTURE](docs/ARCHITECTURE.md) · [FEATURES](docs/FEATURES.md) · [ROADMAP](docs/ROADMAP.md) · [TASKS](docs/TASKS.md) · [UI-GUIDE](docs/UI-GUIDE.md) · [screens](docs/screens/) |

Licence: GPL-3.0 (see `LICENSE`). Secrets are never committed: configs are stored as `*.example` with placeholders (see `config/README.md`).
