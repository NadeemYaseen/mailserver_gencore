-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-05 resources (meeting rooms, equipment). Each resource is a mailbox; the booking agent (webmail task loop,
-- zcommail/resources.py) answers invitations sent to it. `secret` is the resource mailbox's own random password:
-- the agent needs it to sign in to the calendar server (Radicale checks passwords over IMAP).
CREATE TABLE IF NOT EXISTS `emailpanel`.`resources` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(255) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `kind` ENUM('room','equipment') NOT NULL DEFAULT 'room',
  `location` VARCHAR(255) NOT NULL DEFAULT '',
  `capacity` INT UNSIGNED NOT NULL DEFAULT 0,
  `conflicts` ENUM('decline','allow') NOT NULL DEFAULT 'decline',
  `allow_outside` TINYINT(1) NOT NULL DEFAULT 0,
  `max_days` INT UNSIGNED NOT NULL DEFAULT 180,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `secret` VARCHAR(64) NOT NULL,
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_run` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emailpanel`.`resource_bookings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `resource_id` INT UNSIGNED NOT NULL,
  `uid` VARCHAR(255) NOT NULL,
  `summary` VARCHAR(255) NOT NULL DEFAULT '',
  `organizer` VARCHAR(255) NOT NULL DEFAULT '',
  `starts` INT UNSIGNED NOT NULL DEFAULT 0,
  `ends` INT UNSIGNED NOT NULL DEFAULT 0,
  `recurring` TINYINT(1) NOT NULL DEFAULT 0,
  `state` ENUM('accepted','declined','cancelled') NOT NULL,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `ts` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `res_start` (`resource_id`, `starts`),
  KEY `res_uid` (`resource_id`, `uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
