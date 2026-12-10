-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-02: single sign-on (OpenID Connect: Entra ID, Google, Keycloak) for the webmail and the panel.
-- A webmail sign-in through SSO has no mailbox password, so the webmail makes a random secret per sign-in that
-- Dovecot accepts for that mailbox (passdb webmail_token). Only its SHA-256 is stored; it is deleted at sign-out and
-- when the sign-in ends.
CREATE TABLE IF NOT EXISTS `vmail`.`webmail_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(255) NOT NULL,
  `secret_hash` char(64) NOT NULL,
  `session_id` char(64) NOT NULL,
  `created` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `secret_hash` (`secret_hash`),
  KEY `username` (`username`),
  KEY `session_id` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a sign-in on its way through the identity provider (10 minutes at most); tied to the browser by a cookie
CREATE TABLE IF NOT EXISTS `zcommail`.`sso_states` (
  `state_hash` char(64) NOT NULL,
  `browser_hash` char(64) NOT NULL,
  `nonce` varchar(64) NOT NULL,
  `verifier` varchar(128) NOT NULL,
  `next` varchar(255) NOT NULL DEFAULT '',
  `created` int(10) unsigned NOT NULL,
  PRIMARY KEY (`state_hash`),
  KEY `created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- the webmail reads only the SSO settings, not the rest of the panel's settings
CREATE OR REPLACE SQL SECURITY DEFINER VIEW `emailpanel`.`sso_settings` AS
  SELECT `k`, `v` FROM `emailpanel`.`settings` WHERE `k` LIKE 'oidc\_%';
