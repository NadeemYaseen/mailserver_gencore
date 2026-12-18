<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# Upgrades, backups and restores

## Updating

From the panel: **Backups → Update now** (enabled by `./gencore enable-updates`, which the installer runs). It makes
a backup first, then updates, and shows the result on the same page.

From the shell, in the GenCore folder:

```sh
./gencore backup                 # always first
sha256sum -c gencore-mail-0.3.0.tar.gz.sha256      # the new release tar and its checksum file
tar -xzf gencore-mail-0.3.0.tar.gz && cd gencore-mail-0.3.0
./gencore update
```

The new version can be extracted anywhere. `update` finds the running install (or use `--from /old/folder`) and
takes over what it needs from that folder: `docker/.env` (settings and every password), `docker/backup.passphrase`
and the `backups` folder (moved, which is instant on the same disk), and points the panel's Update button at the
new folder. Mail and all other data are in Docker volumes and are not touched. Delete the old folder once the update
has worked. Extracting over the old folder instead (`--strip-components=1`) works too.

With a git checkout instead: `git fetch --tags && git checkout v0.3.0`, then `./gencore update`.

`update` keeps the running images as `:previous`, builds or pulls the new ones, starts them and waits for the health
check. If the new version does not come up it **rolls back** to the previous images on its own. Database migrations
are only ever additive (new tables and columns), so the old version still runs on the migrated database.

Read the release notes before a minor-version jump (0.3 → 0.4): they list any setting to check, and any step to run.

### Supported upgrade paths

| From | To | How |
|---|---|---|
| any 0.x release | the next minor release | `./gencore update`, as above |
| 0.x, several releases behind | the latest | straight to the latest release: migrations run in order, so skipping releases is fine |
| bare-metal GenCore (the original installer) | Docker | backup on the old server, restore on the new one (see [Install](../INSTALL.md#moving-a-bare-metal-gencore-server-to-docker)) |

A downgrade is a restore of the backup taken before the update.

## Backups

- **Nightly**, encrypted (GPG AES-256), with all databases, all mail, DKIM keys, calendars and contacts, certificates
  and settings. Kept for 7 nights by default (panel → **Backups** changes the time and the number kept).
- One file per backup, readable only with the **passphrase** (`docker/backup.passphrase`). **Keep a copy of the
  passphrase away from the server** (a password manager, a printed copy in a safe). Without it, no backup can be
  opened, by you or by anyone else.
- Backups are on the server's own disk. Copy them elsewhere: download them from the panel, or sync the
  `backups/` folder to another machine or a storage service.
- *Test* in the panel opens an archive and checks every file in it without restoring anything.

## Restoring

Everything is replaced by the backup's contents: mail received since the backup is lost unless the sending servers
retry it (they do, for some days, while the server is down).

```sh
./gencore restore backups/gencore-backup-mail.example.com-20270131-030000.tar.zst.gpg
```

It checks the archive and the passphrase first, then asks you to type RESTORE. On a new machine, run
`./gencore install` first or use the setup wizard's *Restore from a GenCore backup*.

## The restore drill

Practise once a quarter, on a spare machine or a virtual machine, never on the live server:

1. Copy the latest backup and the passphrase to the spare machine.
2. Install Docker, check out the same release, `./gencore install --hostname mail-test.example.com --yes`.
3. `./gencore restore <file>`.
4. Check: sign in to webmail as a test user, open old mail, look at a calendar; sign in to the admin panel; compare
   the mailbox count and sizes with the live server (panel → **All domains**).
5. Write down how long it took and anything that went wrong. Delete the machine afterwards: it holds real mail.

CI runs the same steps on every change (`tools/docker-smoke.sh`), and every week installs older releases, updates
them to the current version and restores the old backup into it (`tools/upgrade-test.sh`).
