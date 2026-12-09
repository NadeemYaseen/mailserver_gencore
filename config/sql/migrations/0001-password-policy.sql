-- SPDX-License-Identifier: GPL-3.0-or-later
-- M-05 password policy: the webmail reads only the pw_* settings through this view (the settings table also holds
-- alert tokens). Defaults live in the code; rows appear when an admin saves the Policies page.
CREATE OR REPLACE SQL SECURITY DEFINER VIEW `emailpanel`.`password_policy` AS
  SELECT `k`, `v` FROM `emailpanel`.`settings` WHERE `k` LIKE 'pw\_%';
