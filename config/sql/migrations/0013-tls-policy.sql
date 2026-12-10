-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-06: TLS rules for mail we send to chosen domains (Postfix smtp_tls_policy_maps, map tls_policy.cf).
-- policy: encrypt = always encrypted; verify = encrypted to a server whose certificate matches its MX name;
-- secure = encrypted to a certificate matching the domain; dane-only = only with valid DANE records.
CREATE TABLE IF NOT EXISTS `vmail`.`tls_policy` (
  `domain` VARCHAR(255) NOT NULL,
  `policy` ENUM('encrypt','verify','secure','dane-only') NOT NULL DEFAULT 'encrypt',
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_by` VARCHAR(255) NOT NULL DEFAULT '',
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`domain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
