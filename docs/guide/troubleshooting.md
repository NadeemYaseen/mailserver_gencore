<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# Troubleshooting

Start with **Setup checklist** and **Security Center** in the panel, then `./gencore status` on the server. Every
service logs to `./gencore logs <service>` and to panel → **Logs**.

## Mail does not arrive

1. Panel → **Mail Log**: search for the sender or recipient. *Details → Full trace* shows each step.
   - Not in the log at all: the sending server never reached you. Check the MX record (Setup checklist) and that
     port 25 is open from the internet.
   - *reject*: the line says why (spam score, block list, unknown recipient, DLP rule).
   - Delivered to Junk: see **Spam filter** for the score; add the sender to **Allow & block lists** if it is wrong.
2. **Quarantine**: refused spam is kept there for two weeks.

## Mail does not go out

1. Panel → **Queue**. A message waiting with *deferred* shows the remote server's answer.
   - *Connection timed out* to every server: your provider blocks outbound port 25. Ask them to open it.
   - *550 … PTR / reverse DNS*: ask your hosting provider to set the reverse DNS of your IP to the mail host name.
   - *550 … SPF / DKIM / DMARC*: Setup checklist shows which record is missing or wrong.
   - Listed on a blacklist: **Alerts** names it; most lists have a removal form once the cause is fixed.
2. *Sending limit reached* in the Mail Log: the mailbox hit its hourly limit (**Sending limits**). If the user did not
   send that much mail, the password is probably stolen: change it and check **Security Center**.

## Users cannot sign in

- **Security Center** (banned IP addresses): too many wrong passwords bans the IP address for a while. *Unban* it, but find out
  why first (an old phone with an old password is the usual reason).
- Two-step sign-in is on: mail apps need an **app password**, not the mailbox password.
- The mailbox page → **Devices and networks**: *Allowed networks* may limit where the user can sign in from.
- The admin panel opens only from the networks in **Panel admins**. Locked out? On the server, in the
  repository folder: add your address to `ADMIN_ALLOW` in `docker/.env`, then `./gencore up`.

## Certificate warnings

The Setup checklist shows the certificate's expiry. Let's Encrypt renews on its own once DNS points at the server
and port 80 is reachable. Until then the server uses a self-signed certificate.

## The disk is filling up

Dashboard → disk. The usual causes: large mailboxes (domain page, sorted by size; raise quotas or archive), the mail
archive (Mail archive → retention), and backups (Backups → number kept). `docker system prune` removes old images
after updates.

## A service will not start

`./gencore status` shows which. `./gencore logs <service>` shows why. A configuration change made by hand inside a
container is lost at the next start: change settings in the panel or in `docker/.env`. After fixing,
`./gencore up`. If an update caused it, it should already have rolled back; otherwise restore the backup taken
before the update ([Upgrades](upgrade.md)).
