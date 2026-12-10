# Sizing GenCore Mail (S-08)

The defaults fit a server with up to about **1,000 mailboxes**. For more, give the machine more RAM and CPU and set the
values below in `.env` (next to `compose.yml`), then run `./gencore up` again. Nothing else changes.

## Hardware

| Mailboxes | Active at once (webmail + phones + desktop apps) | vCPU | RAM | Disk (mail, 2 GB per mailbox on average used: 25 %) |
|---|---|---|---|---|
| up to 250 | 100 | 2 | 4 GB | 150 GB |
| up to 1,000 | 400 | 4 | 8 GB | 600 GB |
| up to 2,500 | 1,000 | 8 | 16 GB | 1.5 TB |
| up to 5,000 | 2,000 | 16 | 32 GB | 3 TB |

ClamAV alone needs about 1.5 GB of RAM; Rspamd + Redis about 1 GB. Use SSD storage: Maildir reads many small files,
and the full-text index (Flatcurve) adds about 10 % on top of the mail.

## Settings

| `.env` key | Default | 2,500 mailboxes | 5,000 mailboxes | What it does |
|---|---|---|---|---|
| `IMAP_PROCESS_LIMIT` | 4000 | 6000 | 12000 | Most IMAP connections at once (one process each; a person with a phone and a desktop app uses 2-4) |
| `LOGIN_PROCESSES` | 4 | 8 | 16 | Login processes kept ready for TLS handshakes; about one per vCPU |
| `POSTFIX_PROCESS_LIMIT` | 150 | 250 | 400 | SMTP processes per service (incoming, outgoing, cleanup) |
| `DB_BUFFER_POOL` | 512M | 4G | 8G | MariaDB cache: about a quarter of the RAM |
| `DB_MAX_CONNECTIONS` | 400 | 600 | 1000 | MariaDB connections (Postfix goes through `proxymap`, so few) |
| `WEBMAIL_WORKERS` | 2 | 4 | 8 | Webmail API processes; about one per two vCPU. Live updates are shared through Redis (`GENCORE_REDIS`) |

Fixed settings that already help at this size:

- **Dovecot:** sign-ins are deliberately **not** cached: a removed app password, a changed password or a switched-off
  mailbox must stop working at once (each sign-in is one indexed SQL lookup). Mailbox list indexes are on; IMAP logins
  run in high-performance mode (`restart_request_count = unlimited`).
- **Postfix:** every SQL map is read through `proxymap` (one shared connection pool).
- **Rspamd:** Bayes, rate limits and the allow/block lists live in Redis; maps are files reloaded every 30 s.
- **Webmail:** several worker processes (`WEBMAIL_WORKERS`). Sign-ins, lockouts and scheduled mail are in the
  database, so any worker serves any request. Live updates: one worker per mailbox holds the IMAP IDLE connection (a
  lease in Redis) and publishes new-mail events; every worker passes them to its own open windows, so a person with
  five tabs still costs one IDLE connection. Streams re-check the sign-in every minute, so a sign-out or password
  change on one worker closes the others' streams too.

## Operating system (the Docker host)

```
# /etc/sysctl.d/90-gencore.conf
fs.file-max = 500000
net.core.somaxconn = 4096
net.ipv4.ip_local_port_range = 10240 65000
```

Docker gives each container a high open-files limit already. Check with `./gencore status` after a change.

## Checking it

- Panel → Dashboard: the service health, queue size and disk.
- `docker compose exec dovecot doveadm who | wc -l`: IMAP sessions now.
- `docker compose exec mariadb mariadb -e "SHOW STATUS LIKE 'Threads_connected'"`.
- The load test (roadmap G-02) gives the numbers for this table on real hardware; until then they are estimates.
