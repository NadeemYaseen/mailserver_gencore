-- SPDX-License-Identifier: GPL-3.0-or-later
-- I-01: mailboxes whose password lives in the organisation's directory (LDAP / Active Directory).
-- auth_source '' = local password (mailbox.password); 'ldap' = Dovecot checks the password against the directory,
-- and mailbox.password stays empty. The webmail sees only the scheme through the view: 'LDAP' for these.
ALTER TABLE `vmail`.`mailbox` ADD COLUMN IF NOT EXISTS `auth_source` varchar(16) NOT NULL DEFAULT '' AFTER `password`;
CREATE OR REPLACE SQL SECURITY DEFINER VIEW `vmail`.`mailbox_pw_scheme` AS
  SELECT `username`, IF(`auth_source` <> '', 'LDAP', SUBSTRING_INDEX(`password`, '}', 1)) AS `scheme` FROM `vmail`.`mailbox`;
