-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-02 allow and block lists: whole server ('@.'), one domain ('@example.com') or one mailbox ('user@example.com').
-- pattern = a sender address, '@domain' (and its subdomains) or an IP address / range. Written by the panel,
-- turned into a map for the Rspamd plugin gencore_lists by gencore-ratelimit-sync.
CREATE TABLE IF NOT EXISTS `emailpanel`.`sender_lists` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `owner` varchar(255) NOT NULL,
  `kind` enum('allow','block') NOT NULL,
  `pattern` varchar(255) NOT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_by` varchar(255) NOT NULL DEFAULT '',
  `created` datetime NOT NULL DEFAULT current_timestamp(),
  `hits` int(10) unsigned NOT NULL DEFAULT 0,
  `last_hit` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `owner_pattern` (`owner`, `pattern`),
  KEY `kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
