# Database schema and migrations (roadmap D-06)

- `schema/0000-baseline.sql`: the whole schema (databases `vmail`, `emailpanel`, `zcommail`, `fail2ban`), structure
  only, plus the default rows a fresh install needs (global sending limit, fail2ban jails). Exported from the dev
  server on 2026-12-09 and checked column-for-column against it. Safe to run twice.
- `migrations/NNNN-short-name.sql`: every later change, numbered, applied once in order. Write them so they can be
  re-run (`IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`). **Never edit a migration that has been applied**: the runner
  stores a SHA-256 of each file and stops when one changes. Add a new one instead.
- `history/`: the hand-applied scripts from before the baseline (already contained in it). Kept for the record.

Run `config/sbin/gencore-migrate` (`--status` to look). It applies the baseline to an empty server, adopts an
existing server (installed before D-06) without running it, then applies new migrations, and records everything in
`emailpanel.schema_migrations`. `GENCORE_SQL_DIR` points at this folder, `MARIADB` is the client command.

DB users and their grants are created by the installer from `users.sql.template` (passwords from `.env`).
