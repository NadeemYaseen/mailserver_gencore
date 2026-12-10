-- SPDX-License-Identifier: GPL-3.0-or-later
-- C-09 retention policies and legal hold.
-- retention_policies: mail older than `days` in `folder` ('*' = every folder) of the mailboxes in `scope`
-- ('*', '@domain' or one address) is removed by gencore-retention (nightly).
-- legal_holds: mailboxes ('user@domain') or domains ('@domain') whose mail must be kept: retention skips them, the
-- panel refuses to delete them, and gencore-purge-deleted keeps the files of a held mailbox that was deleted earlier.
CREATE TABLE IF NOT EXISTS `emailpanel`.`retention_policies` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope` VARCHAR(255) NOT NULL DEFAULT '*',
  `folder` VARCHAR(255) NOT NULL DEFAULT '*',
  `days` INT UNSIGNED NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_run` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_removed` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emailpanel`.`legal_holds` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target` VARCHAR(255) NOT NULL,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `target` (`target`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
