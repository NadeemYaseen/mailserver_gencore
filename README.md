# GenCore Mail

A self-hosted mail platform: Postfix, Dovecot and Rspamd underneath, with a modern admin panel and a PWA webmail on top. Everything is manageable from the browser.

> Status: **pre-release (v0.2 in progress)**. Docker install: `./gencore install --hostname mail.example.com` (see [INSTALL](docs/INSTALL.md)); tested end to end in CI. The browser setup wizard follows (D-07).

| Part | Path | Tech |
|---|---|---|
| Admin panel ("Email Panel") | `panel/` | PHP 8.4, Tabler 1.7, ApexCharts |
| Webmail ("GenCore Mail") | `webmail/server` (API), `webmail/next` (new app, source), `webmail/web` (old build) | Python FastAPI; Preact + TypeScript |
| Docker stack and CLI | `docker/`, `gencore` | Debian 13 images, Compose |
| Server configuration | `config/` | Postfix 3.10, Dovecot 2.4, Rspamd 3.12, ClamAV, MariaDB 11.8, nginx, Radicale, fail2ban, nftables |
| Docs | `docs/` | **[Guides](docs/guide/index.md)** · [INSTALL](docs/INSTALL.md) · [ARCHITECTURE](docs/ARCHITECTURE.md) · [FEATURES](docs/FEATURES.md) · [ROADMAP](docs/ROADMAP.md) · [TASKS](docs/TASKS.md) · [UI-GUIDE](docs/UI-GUIDE.md) · [screens](docs/screens/) |

Licence: GPL-3.0 (see `LICENSE`). Secrets are never committed: configs are stored as `*.example` with placeholders (see `config/README.md`).
