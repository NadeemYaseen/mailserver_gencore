-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-09 mailbox imports: copy mail from another server (Gmail, Microsoft 365, any IMAP) into a GenCore mailbox.
-- Run by gencore-import (Dovecot dsync over imapc). The source password/token is kept only until the job ends.
CREATE TABLE IF NOT EXISTS `emailpanel`.`import_jobs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mailbox` varchar(255) NOT NULL,
  `src_host` varchar(255) NOT NULL,
  `src_port` smallint unsigned NOT NULL DEFAULT 993,
  `src_tls` enum('imaps','starttls','none') NOT NULL DEFAULT 'imaps',
  `src_user` varchar(255) NOT NULL,
  `auth` enum('password','xoauth2') NOT NULL DEFAULT 'password',
  `secret` text NOT NULL,
  `state` enum('queued','running','done','failed','cancelled') NOT NULL DEFAULT 'queued',
  `total` int unsigned NOT NULL DEFAULT 0,
  `copied` int unsigned NOT NULL DEFAULT 0,
  `folders` text NOT NULL,
  `error` text NOT NULL,
  `pid` int unsigned NOT NULL DEFAULT 0,
  `runs` int unsigned NOT NULL DEFAULT 0,
  `created_by` varchar(255) NOT NULL DEFAULT '',
  `created` int unsigned NOT NULL DEFAULT 0,
  `started` int unsigned NOT NULL DEFAULT 0,
  `finished` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `state` (`state`),
  KEY `mailbox` (`mailbox`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
