-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-03 spam thresholds: whole server ('@.'), one domain ('@example.com') or one mailbox ('user@example.com').
-- NULL = inherit (mailbox -> domain -> server -> Rspamd actions.conf). Written by the panel's Spam filter page,
-- turned into a map for the Rspamd plugin gencore_spam by gencore-ratelimit-sync.
CREATE TABLE IF NOT EXISTS `emailpanel`.`spam_settings` (
  `owner` varchar(255) NOT NULL,
  `junk_score` decimal(5,1) DEFAULT NULL,
  `reject_score` decimal(5,1) DEFAULT NULL,
  `updated_by` varchar(255) NOT NULL DEFAULT '',
  `updated` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`owner`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
