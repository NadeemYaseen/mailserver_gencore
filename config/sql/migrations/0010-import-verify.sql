-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-09: an old server with a self-signed certificate can still be imported from (src_verify = 0, chosen per job).
ALTER TABLE `emailpanel`.`import_jobs` ADD COLUMN IF NOT EXISTS `src_verify` tinyint(1) NOT NULL DEFAULT 1 AFTER `src_tls`;
