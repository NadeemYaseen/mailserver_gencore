-- SPDX-License-Identifier: GPL-3.0-or-later
-- C-08 archive (journal). Postfix always_bcc sends a copy of every message to the journal mailbox; gencore-archive
-- ingest moves each copy into the write-once store (/var/vmail/archive, gzip) and indexes it here.
-- chain = SHA-256(previous chain + sha256 + ts): changing, removing or reordering a row breaks every later chain value.
-- Rows removed by archive retention keep their index entry (path = '') so the chain still verifies.
CREATE TABLE IF NOT EXISTS `emailpanel`.`archive` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ts` INT UNSIGNED NOT NULL,
  `msg_date` INT UNSIGNED NOT NULL DEFAULT 0,
  `msgid` VARCHAR(255) NOT NULL DEFAULT '',
  `sender` VARCHAR(255) NOT NULL DEFAULT '',
  `hdr_rcpts` TEXT NOT NULL,
  `env_rcpts` TEXT NOT NULL,
  `env_done` TINYINT(1) NOT NULL DEFAULT 0,
  `subject` VARCHAR(500) NOT NULL DEFAULT '',
  `size` INT UNSIGNED NOT NULL DEFAULT 0,
  `sha256` CHAR(64) NOT NULL,
  `chain` CHAR(64) NOT NULL,
  `path` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `ts` (`ts`),
  KEY `msgid` (`msgid`(100)),
  KEY `sender` (`sender`(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- exports asked for in the panel; gencore-archive export ID writes a zip of .eml files
CREATE TABLE IF NOT EXISTS `emailpanel`.`archive_exports` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ids` MEDIUMTEXT NOT NULL,
  `label` VARCHAR(255) NOT NULL DEFAULT '',
  `state` ENUM('new','done','failed') NOT NULL DEFAULT 'new',
  `file` VARCHAR(255) NOT NULL DEFAULT '',
  `count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
