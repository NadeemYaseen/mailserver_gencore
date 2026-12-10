-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-03 REST API keys and webhooks.
-- api_keys: the secret is shown once; only its SHA-256 is kept. scopes: JSON list such as ["mailboxes:read"].
-- domain: '' = every domain, otherwise the key only sees and changes that domain.
CREATE TABLE IF NOT EXISTS `emailpanel`.`api_keys` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `prefix` CHAR(8) NOT NULL,
  `hash` CHAR(64) NOT NULL,
  `scopes` TEXT NOT NULL,
  `domain` VARCHAR(255) NOT NULL DEFAULT '',
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  `expires` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_used` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_ip` VARCHAR(46) NOT NULL DEFAULT '',
  `revoked` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `prefix` (`prefix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- webhooks: alert events (emailpanel.events) are posted as JSON, signed with HMAC-SHA256 of the body (header
-- X-GenCore-Signature: sha256=<hex>). kinds: '*' or a comma list of event kinds; min_severity filters.
CREATE TABLE IF NOT EXISTS `emailpanel`.`webhooks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `url` VARCHAR(500) NOT NULL,
  `kinds` VARCHAR(255) NOT NULL DEFAULT '*',
  `min_severity` ENUM('info','medium','high') NOT NULL DEFAULT 'medium',
  `secret` VARCHAR(64) NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `last_event` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_status` VARCHAR(120) NOT NULL DEFAULT '',
  `last_ts` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
