-- SPDX-License-Identifier: GPL-3.0-or-later
-- S-05a: secure-message portal. A message marked "send securely" (by the sender in GenCore Mail, or by a data
-- protection rule) does not travel to outside recipients in plain text: each one gets a link instead. The message
-- is stored encrypted (AES-256-GCM) with a key that exists only in that recipient's link (key_hash = SHA-256 of it).
CREATE TABLE IF NOT EXISTS `vmail`.`secure_messages` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sender` varchar(255) NOT NULL,
  `recipient` varchar(255) NOT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `msgid` varchar(255) NOT NULL DEFAULT '',
  `via` varchar(16) NOT NULL DEFAULT 'sender',
  `key_hash` char(64) NOT NULL,
  `blob` longblob NOT NULL,
  `size` int(10) unsigned NOT NULL DEFAULT 0,
  `created` int(10) unsigned NOT NULL,
  `expires` int(10) unsigned NOT NULL,
  `opened` int(10) unsigned NOT NULL DEFAULT 0,
  `views` int(10) unsigned NOT NULL DEFAULT 0,
  `replies` int(10) unsigned NOT NULL DEFAULT 0,
  `revoked` tinyint(1) NOT NULL DEFAULT 0,
  `code_hash` char(64) NOT NULL DEFAULT '',
  `code_expires` int(10) unsigned NOT NULL DEFAULT 0,
  `code_tries` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `codes_sent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `codes_window` int(10) unsigned NOT NULL DEFAULT 0,
  `pass_hash` char(64) NOT NULL DEFAULT '',
  `pass_expires` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `sender` (`sender`),
  KEY `created` (`created`),
  KEY `expires` (`expires`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- the engine (vmail login) and the portal (webmail) read only these settings
CREATE OR REPLACE SQL SECURITY DEFINER VIEW `emailpanel`.`secure_settings` AS
  SELECT `k`, `v` FROM `emailpanel`.`settings` WHERE `k` LIKE 'secure\_%';

ALTER TABLE `emailpanel`.`dlp_rules` MODIFY `mode` ENUM('monitor','block','hold','secure') NOT NULL DEFAULT 'monitor';
