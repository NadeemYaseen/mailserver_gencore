-- SPDX-License-Identifier: GPL-3.0-or-later
-- The webmail is at /app/ (it was also at /app-next/ for a while): notice texts an admin saved keep working links.
UPDATE `emailpanel`.`settings` SET `v` = REPLACE(`v`, '/app-next/', '/app/')
 WHERE `k` LIKE 'tpl\_%' AND `v` LIKE '%/app-next/%';
UPDATE `emailpanel`.`branding` SET `v` = REPLACE(`v`, '/app-next/', '/app/')
 WHERE `v` LIKE '%/app-next/%';
