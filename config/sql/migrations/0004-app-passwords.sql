-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-04 app passwords: extra passwords for mail apps (IMAP, POP3, SMTP, CalDAV/CardDAV), one per device, each can be
-- revoked alone. secret_hash = SHA-256 of the generated password: it is 20 random characters (about 118 bits), so a
-- fast unsalted hash is safe and lets Dovecot's second passdb match it in SQL. Never usable to sign in to the webmail.
CREATE TABLE IF NOT EXISTS `vmail`.`app_passwords` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(255) NOT NULL,
  `name` varchar(100) NOT NULL,
  `secret_hash` char(64) NOT NULL,
  `created` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `secret_hash` (`secret_hash`),
  KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
