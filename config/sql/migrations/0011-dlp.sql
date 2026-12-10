-- SPDX-License-Identifier: GPL-3.0-or-later
-- v0.4 DLP (C-01, C-02, C-05): rules checked by the Rspamd plugin gencore_dlp (map written by gencore-ratelimit-sync)
-- and the incidents it reports (collected from Redis by gencore-dlp). Matches are stored masked, never in full.
CREATE TABLE IF NOT EXISTS `emailpanel`.`dlp_rules` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `mode` enum('monitor','block') NOT NULL DEFAULT 'monitor',
  `direction` enum('out','in','both') NOT NULL DEFAULT 'out',
  `scope` varchar(255) NOT NULL DEFAULT '*',
  `external_only` tinyint(1) NOT NULL DEFAULT 1,
  `match_any` tinyint(1) NOT NULL DEFAULT 1,
  `detectors` text NOT NULL,
  `hits` int unsigned NOT NULL DEFAULT 0,
  `last_hit` int unsigned NOT NULL DEFAULT 0,
  `created_by` varchar(255) NOT NULL DEFAULT '',
  `created` int unsigned NOT NULL DEFAULT 0,
  `updated` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emailpanel`.`dlp_incidents` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `ts` int unsigned NOT NULL,
  `rule_id` int unsigned NOT NULL,
  `rule_name` varchar(120) NOT NULL DEFAULT '',
  `mode` varchar(16) NOT NULL DEFAULT '',
  `direction` varchar(8) NOT NULL DEFAULT '',
  `sender` varchar(255) NOT NULL DEFAULT '',
  `rcpts` text NOT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `matches` text NOT NULL,
  `uid` varchar(64) NOT NULL DEFAULT '',
  `size` int unsigned NOT NULL DEFAULT 0,
  `reviewed` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ts` (`ts`),
  KEY `rule` (`rule_id`, `ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
