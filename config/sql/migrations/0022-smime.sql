-- SPDX-License-Identifier: GPL-3.0-or-later
-- S-05b: S/MIME in GenCore Mail. smime_keys = each user's own certificate (the PKCS#12 file as uploaded; its
-- password encrypted with a key kept outside the database). smime_certs = other people's certificates, collected
-- from signed mail, used to encrypt to them.
CREATE TABLE IF NOT EXISTS `zcommail`.`smime_keys` (
  `email` varchar(255) NOT NULL,
  `p12` blob NOT NULL,
  `pass_enc` varbinary(1024) NOT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `not_after` int(10) unsigned NOT NULL,
  `created` int(10) unsigned NOT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `zcommail`.`smime_certs` (
  `address` varchar(255) NOT NULL,
  `cert_pem` text NOT NULL,
  `not_after` int(10) unsigned NOT NULL,
  `source` varchar(32) NOT NULL DEFAULT '',
  `updated` int(10) unsigned NOT NULL,
  PRIMARY KEY (`address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
