-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-07 send as an address that is not a mailbox (an alias / group address like info@, or an address of an alias
-- domain). Read by Postfix's sender_login_maps and by the webmail's "From" list. Mailbox delegates stay in
-- zcom_shared_access (panel -> Shared mailboxes).
CREATE TABLE IF NOT EXISTS `vmail`.`send_as` (
  `address` varchar(255) NOT NULL,
  `member` varchar(255) NOT NULL,
  `created_by` varchar(255) NOT NULL DEFAULT '',
  `created` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`address`, `member`),
  KEY `member` (`member`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
