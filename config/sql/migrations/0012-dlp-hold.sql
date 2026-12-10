-- SPDX-License-Identifier: GPL-3.0-or-later
-- v0.4 C-04: DLP rules can hold a message for approval. The message waits in Postfix's hold queue (queue id qid);
-- gencore-dlp records it here from the incident, and releases (postsuper -H) or removes (postsuper -d) it.
ALTER TABLE `emailpanel`.`dlp_rules` MODIFY `mode` ENUM('monitor','block','hold') NOT NULL DEFAULT 'monitor';

CREATE TABLE IF NOT EXISTS `emailpanel`.`dlp_holds` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ts` INT UNSIGNED NOT NULL,
  `qid` VARCHAR(32) NOT NULL,
  `uid` VARCHAR(64) NOT NULL DEFAULT '',
  `rule_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `rule_name` VARCHAR(120) NOT NULL DEFAULT '',
  `sender` VARCHAR(255) NOT NULL DEFAULT '',
  `rcpts` TEXT,
  `subject` VARCHAR(255) NOT NULL DEFAULT '',
  `size` INT UNSIGNED NOT NULL DEFAULT 0,
  `state` ENUM('held','released','rejected','expired','gone') NOT NULL DEFAULT 'held',
  `acted_by` VARCHAR(255) NOT NULL DEFAULT '',
  `acted_ts` INT UNSIGNED NOT NULL DEFAULT 0,
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `qid` (`qid`),
  KEY `state_ts` (`state`, `ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
