-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-04 mailing lists. A list is a vmail.maillists row (Postfix: transport 'gencore-list:<address>'); the list engine
-- (config/sbin/gencore-list, a Postfix pipe) keeps members, held posts and the archive here. `secret` signs the
-- one-click unsubscribe and confirmation links (HMAC). `settings` (existing column) is JSON, see the engine.
ALTER TABLE `vmail`.`maillists` ADD COLUMN IF NOT EXISTS `secret` VARCHAR(64) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS `vmail`.`list_members` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `name` VARCHAR(120) NOT NULL DEFAULT '',
  `status` ENUM('active','pending','unsubscribed','disabled') NOT NULL DEFAULT 'active',
  `moderator` TINYINT(1) NOT NULL DEFAULT 0,
  `token` VARCHAR(64) NOT NULL DEFAULT '',          -- pending confirmation
  `bounces` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_bounce` INT UNSIGNED NOT NULL DEFAULT 0,
  `source` VARCHAR(20) NOT NULL DEFAULT 'admin',    -- admin, self, import, api
  `created` INT UNSIGNED NOT NULL,
  `updated` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `list_email` (`list_id`, `email`),
  KEY `status` (`list_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `vmail`.`list_held` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `sender` VARCHAR(255) NOT NULL,
  `subject` VARCHAR(255) NOT NULL DEFAULT '',
  `reason` VARCHAR(60) NOT NULL,
  `raw` LONGBLOB NOT NULL,                          -- zlib-compressed message
  `status` ENUM('held','approved','rejected','sent') NOT NULL DEFAULT 'held',
  `decided_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `list_status` (`list_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `vmail`.`list_archive` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `msgid` VARCHAR(255) NOT NULL DEFAULT '',
  `sender` VARCHAR(255) NOT NULL,
  `subject` VARCHAR(255) NOT NULL DEFAULT '',
  `recipients` INT UNSIGNED NOT NULL DEFAULT 0,
  `raw` LONGBLOB NOT NULL,                          -- zlib-compressed message as received
  `created` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `list_created` (`list_id`, `created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
