-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-04 two-step sign-in for mailbox users in the webmail (TOTP). recovery = JSON list of SHA-256 hashes of the unused
-- one-time recovery codes. A row with enabled = 0 is a setup that was started but not confirmed yet.
CREATE TABLE IF NOT EXISTS `zcommail`.`user_2fa` (
  `email` varchar(255) NOT NULL,
  `secret` varchar(64) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `last_step` bigint(20) unsigned NOT NULL DEFAULT 0,
  `recovery` text NOT NULL,
  `created` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
