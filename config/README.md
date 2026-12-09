# config/

A snapshot of the live server's configuration (mail.azzmedical.info, Debian 13), taken on 2026-12-08.

- **These files are templates (D-03).** Every credential and every host-specific value is a named placeholder
  `__NAME__`, filled by `sbin/gencore-render` from the environment (the installer's `.env`) and a defaults file:
  `gencore/render-defaults.server.env` for a single server, the Docker defaults for containers. Rendering with the
  single-server defaults reproduces the dev server's live files (checked 2026-12-09). A placeholder with no value
  stops the render, so a half-filled file never goes live. `gencore-render --list config` shows every name.
- Passwords: `DB_PASS_VMAIL` (Postfix/Dovecot lookups), `DB_PASS_VMAILADMIN` (panel, Dovecot writes),
  `DB_PASS_ZCOMMAIL` (webmail), `DB_PASS_PANEL`, `DB_PASS_EXT`, `DB_PASS_F2B`, `DB_PASS_ALERT`, `DB_PASS_MAINT`,
  `RSPAMD_UI_PASSWORD_HASH`. DB users and grants: `sql/users.sql.template`; schema: `sql/` (see its README).
- Not included on purpose: DKIM private keys, the VAPID private key, TLS keys, `/root/.gencore-secrets`, and the real admin IP allow list.
- Code finds other services through settings with single-server defaults: `GENCORE_DB_HOST` (scripts, via
  `gencore_site.db_connect`), `DB_HOST` (panel), `[db] host`, `[mail] relay_host/sieve_host`, `[dav] host` (webmail).

| Folder | Live path |
|---|---|
| postfix/ | /etc/postfix (main.cf, master.cf, mysql/*.cf) |
| dovecot/ | /etc/dovecot/dovecot.conf (+ conf.d) |
| rspamd/ | /etc/rspamd/local.d |
| nginx/ | /etc/nginx/sites-available/mail.azzmedical.info, templates/, snippets/, conf.d/ |
| fail2ban/ | /etc/fail2ban/{jail.d,filter.d,action.d} |
| systemd/ | /etc/systemd/system/zcom-mail* |
| cron/, logrotate/ | /etc/cron.d, /etc/logrotate.d |
| sbin/ | /usr/local/sbin (panel helpers, backup, ratelimit sync) |
| radicale/, sieve/, letsencrypt/ | /etc/radicale, /var/vmail/sieve, renewal hook |
| email-panel/, zcom-mail/ | /etc/email-panel, /etc/zcom-mail |
| nftables.conf | /etc/nftables.conf |
