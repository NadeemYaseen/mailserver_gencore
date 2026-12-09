-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-01 quarantine: copies of incoming mail refused for its spam score, one row per recipient. Filled by
-- gencore-quarantine from Redis (Rspamd plugin gencore_quarantine); the message itself is a file under
-- /var/lib/gencore/quarantine. release_req = 1: asked for by the user in the webmail; the job delivers it.
CREATE TABLE IF NOT EXISTS `emailpanel`.`quarantine` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `uid` varchar(64) NOT NULL,
  `rcpt` varchar(255) NOT NULL,
  `sender` varchar(255) NOT NULL DEFAULT '',
  `subject` varchar(500) NOT NULL DEFAULT '',
  `score` decimal(6,2) NOT NULL DEFAULT 0,
  `symbols` text NOT NULL,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `ts` int(10) unsigned NOT NULL,
  `size` int(10) unsigned NOT NULL DEFAULT 0,
  `preview` text NOT NULL,
  `file` varchar(255) NOT NULL,
  `state` enum('held','released','deleted') NOT NULL DEFAULT 'held',
  `release_req` tinyint(1) NOT NULL DEFAULT 0,
  `acted_by` varchar(255) NOT NULL DEFAULT '',
  `acted_ts` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uid_rcpt` (`uid`, `rcpt`),
  KEY `rcpt_ts` (`rcpt`, `ts`),
  KEY `state_ts` (`state`, `ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
