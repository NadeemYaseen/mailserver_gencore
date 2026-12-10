-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-14 quota notices: the highest warning level (percent) each mailbox was told about; re-armed when usage drops.
CREATE TABLE IF NOT EXISTS `emailpanel`.`quota_notice` (
  `username` varchar(255) NOT NULL,
  `level` tinyint unsigned NOT NULL DEFAULT 0,
  `ts` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M-14 branding (panel -> Branding & notices): public values only (name, logo, colour, support address, notice
-- sender). Read by the webmail's /brand and by the notices; nothing secret may go here.
CREATE TABLE IF NOT EXISTS `emailpanel`.`branding` (
  `k` varchar(64) NOT NULL,
  `v` mediumtext NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
