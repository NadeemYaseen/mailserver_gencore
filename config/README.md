# config/

A snapshot of the live server's configuration (mail.azzmedical.info, Debian 13), taken on 2026-12-08.

- Files ending in **`.example` had every credential replaced** with a placeholder: `__VMAIL_RO__`, `__VMAIL_ADMIN__`, `__ZCOMMAIL__`, `__EP_*__` (named after the keys in `/root/.gencore-secrets` on the server) or `__CHANGE_ME__`.
- Not included on purpose: DKIM private keys, the VAPID private key, TLS keys, `/root/.gencore-secrets`, and the real admin IP allow list.
- These files document the current bare-metal install. In v0.2 they become templates rendered by the containers' entrypoints from `.env` (see `docs/ROADMAP.md`).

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
